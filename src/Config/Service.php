<?php

/**
 * Active connection save, validation, and Webhook bootstrap workflow.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Config;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error as ApiError;
/**
 * Applies one connection form without mutating stored configuration on failure.
 */
final class Service
{
    public const CHECK_HOOK = 'tlypay_givewp_check_connection';
    /** A newer check or connection replaced the one this check read; its result is out of date. */
    public const CONNECTION_CHANGED = 'connection_changed';
    public const EARLY_HOOK = 'tlypay_givewp_refresh_connection';
    private const MIN_EARLY_CHECK_SECS = 30;
    private const MAX_EARLY_CHECK_SECS = 3600;
    // Check results by which only the Store's current pricing currency no longer fits new checkouts.
    private const PRICING_CURRENCY_ERRS = array('currency_mismatch', 'fiat_required');
    /**
     * Creates the workflow from persistence and HTTP adapters.
     *
     * @param Repository $repository Protected option repository.
     * @param Client     $client     Public API client.
     */
    public function __construct(private readonly \TlyPay\GiveWp\Config\Repository $repository, private readonly Client $client)
    {
    }
    /**
     * Validates and saves the submitted active connection.
     *
     * @param array<string, mixed> $input Submitted fields.
     * @throws ValidationError On any rejected input or upstream result.
     */
    public function save(array $input) : void
    {
        $current = $this->repository->get();
        $candidate = $current;
        $candidate['api_key'] = \TlyPay\GiveWp\Config\Connection::replace_secret((string) $current['api_key'], \is_string($input['api_key'] ?? null) ? $input['api_key'] : '');
        $candidate['webhook_secret'] = \TlyPay\GiveWp\Config\Connection::replace_secret((string) $current['webhook_secret'], \is_string($input['webhook_secret'] ?? null) ? $input['webhook_secret'] : '');
        $candidate['pending_webhook_secret'] = \TlyPay\GiveWp\Config\Connection::replace_secret((string) $current['pending_webhook_secret'], \is_string($input['pending_webhook_secret'] ?? null) ? $input['pending_webhook_secret'] : '');
        if (\true === ($input['replace_pending_webhook_secret'] ?? \false) && '' === ($input['pending_webhook_secret'] ?? null)) {
            $candidate['pending_webhook_secret'] = '';
        }
        $webhook_endpoint_id = \is_string($input['webhook_endpoint_id'] ?? null) ? \trim($input['webhook_endpoint_id']) : '';
        if ('' !== $webhook_endpoint_id) {
            $candidate['endpoint_ref'] = $webhook_endpoint_id;
        }
        $this->validate_secret_shapes($candidate);
        $candidate = $this->validate_connection($candidate);
        if (!$this->repository->save($candidate)) {
            throw new \TlyPay\GiveWp\Config\ValidationError('persistence_failed');
        }
    }
    /** Registers periodic validation using WordPress cron. */
    public function register_health_check() : void
    {
        $check = function () : void {
            $this->refresh();
        };
        add_action(self::CHECK_HOOK, $check);
        add_action(self::EARLY_HOOK, $check);
        $this->schedule_health_check();
    }
    /** Schedules one recurring check only for a configured connection. */
    public function schedule_health_check() : void
    {
        if ('' !== $this->repository->get()['api_key'] && \false === wp_next_scheduled(self::CHECK_HOOK)) {
            wp_schedule_event(\time(), 'hourly', self::CHECK_HOOK);
        }
    }
    /** Stops periodic checks when the plugin is deactivated, preserving order recovery data. */
    public static function stop_health_check() : void
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK);
        wp_clear_scheduled_hook(self::EARLY_HOOK);
    }
    /**
     * Forgets the local connection after an explicit administrator decision.
     *
     * Credentials, Secrets and the Store binding are removed and the periodic check stops.
     * Order and notification tables are kept; payments of the old binding resume only when
     * the same Store is connected again.
     *
     * @throws ValidationError When WordPress cannot remove the option.
     */
    public function disconnect() : void
    {
        self::stop_health_check();
        if (!$this->repository->delete()) {
            throw new \TlyPay\GiveWp\Config\ValidationError('persistence_failed');
        }
    }
    /**
     * Revalidates saved credentials without discarding them.
     *
     * Only a definitive rejection (credentials, Store, currency, Webhook binding) withdraws the gateway.
     * A transient API failure keeps the stored readiness, records the code for the admin page and asks
     * for an earlier connection check instead of hiding TLY Pay at checkout until the hourly run.
     *
     * @return array<int,array<string,mixed>>|string Accepted assets saved by this check, or its failure code.
     */
    public function refresh() : array|string
    {
        $current = $this->repository->get();
        if ('' === $current['api_key']) {
            return 'api_key_required';
        }
        try {
            $this->validate_secret_shapes($current);
            $candidate = $this->validate_connection($current);
        } catch (\TlyPay\GiveWp\Config\ValidationError $err) {
            // Written only while the checked connection is still the stored one.
            $this->record_failed_check($current, $err);
            return $err->public_code;
        }
        try {
            if (!$this->repository->replace($current, $candidate)) {
                return self::CONNECTION_CHANGED;
            }
        } catch (\TlyPay\GiveWp\Config\ValidationError $err) {
            // Nothing was saved; the stored readiness stands until the earlier check runs.
            $this->schedule_early_check();
            return $err->public_code;
        }
        try {
            $acknowledged = $this->synchronize_profile($candidate);
            // The acknowledgement may have been in flight when the merchant replaced the Store.
            if (!$this->repository->replace($acknowledged, $acknowledged)) {
                return self::CONNECTION_CHANGED;
            }
        } catch (\TlyPay\GiveWp\Config\ValidationError $err) {
            if (self::CONNECTION_CHANGED === $err->public_code) {
                // A newer check or connection already wrote its result; this one is out of date.
                return $err->public_code;
            }
            $latest = $this->repository->get();
            if ($latest['api_key'] === $candidate['api_key'] && $latest['endpoint_ref'] === $candidate['endpoint_ref']) {
                $this->record_failed_check($latest, $err);
            }
            return $err->public_code;
        }
        return $candidate['payment_assets'];
    }
    /**
     * Stores the outcome of a failed check: a definitive rejection withdraws the gateway, a
     * transient failure keeps it and schedules the next check early.
     *
     * A connection replaced while the check ran is left as it is.
     *
     * @param array<string, mixed> $connection Stored connection the check ran against.
     * @param ValidationError      $err        Check failure.
     */
    private function record_failed_check(array $connection, \TlyPay\GiveWp\Config\ValidationError $err) : void
    {
        $failed = $connection;
        $failed['last_err'] = $err->public_code;
        if (!$err->retryable) {
            $failed['ready'] = \false;
        }
        try {
            if (!$this->repository->replace($connection, $failed)) {
                return;
            }
        } catch (\TlyPay\GiveWp\Config\ValidationError) {
            $this->schedule_early_check();
            return;
        }
        if ($err->retryable) {
            $this->schedule_early_check($err->retry_after_secs);
        }
    }
    /**
     * Schedules one connection check sooner than the recurring run, honoring a server `Retry-After`
     * within a sane range and falling back to the packaged recovery delay. A pending check due by
     * then is reused, so repeated requests never add more than one.
     *
     * @param int|null $retry_after_secs Server-requested wait, when announced.
     */
    public function schedule_early_check(?int $retry_after_secs = null) : void
    {
        $delay = null === $retry_after_secs ? \TlyPay\GiveWp\Config\Release::payment_recovery_delay_secs() : \min(\max($retry_after_secs, self::MIN_EARLY_CHECK_SECS), self::MAX_EARLY_CHECK_SECS);
        $run_at = \time() + $delay;
        $next = wp_next_scheduled(self::CHECK_HOOK);
        if (\is_int($next) && $next <= $run_at || wp_next_scheduled(self::EARLY_HOOK)) {
            return;
        }
        wp_schedule_single_event($run_at, self::EARLY_HOOK);
    }
    /**
     * Saves authoritative secrets before acknowledging them to the app.
     *
     * @throws ValidationError When synchronization or durable persistence fails; with the retryable
     *                         `connection_changed` when another request replaced the connection meanwhile.
     */
    public function synchronize() : void
    {
        $this->synchronize_profile($this->repository->get());
    }
    /**
     * Acknowledge the same connection whose store details were checked.
     *
     * @param array<string,mixed> $current Stored profile, including its webhook proof.
     * @return array<string,mixed> Profile saved before acknowledgement.
     * @throws ValidationError When the stored connection changes or the service cannot acknowledge it.
     */
    private function synchronize_profile(array $current) : array
    {
        $proof = '' !== $current['pending_webhook_secret'] ? $current['pending_webhook_secret'] : $current['webhook_secret'];
        try {
            $result = $this->client->synchronize_connection((string) $current['api_key'], (string) $current['endpoint_ref'], $this->webhook_url(), (string) $proof, \false);
            if (!\is_string($result['webhook_secret'] ?? null) || '' === $result['webhook_secret'] || !\is_string($result['pending_webhook_secret'] ?? null)) {
                throw new \TlyPay\GiveWp\Config\ValidationError('invalid_webhook_response');
            }
            $candidate = \array_replace($current, \array_intersect_key($result, \array_flip(array('webhook_secret', 'pending_webhook_secret'))));
            $this->validate_secret_shapes($candidate);
            if (!$this->repository->replace($current, $candidate)) {
                throw new \TlyPay\GiveWp\Config\ValidationError(self::CONNECTION_CHANGED, \true);
            }
            $proof = '' !== $candidate['pending_webhook_secret'] ? $candidate['pending_webhook_secret'] : $candidate['webhook_secret'];
            $this->client->synchronize_connection((string) $candidate['api_key'], (string) $candidate['endpoint_ref'], $this->webhook_url(), (string) $proof, \true);
            return $candidate;
        } catch (ApiError $err) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the wrapped error carries only a stable code and typed retry facts.
            throw \TlyPay\GiveWp\Config\ValidationError::from_api($err);
        }
    }
    /** Recomputes gateway readiness from persisted facts and current GiveWP context. */
    public function gateway_ready() : bool
    {
        $connection = $this->repository->get();
        return \true === $connection['ready'] && self::binding_ready($connection) && 'fiat' === $connection['primary_source_kind'] && \strtoupper((string) $connection['primary_source_ref']) === \strtoupper(give_get_currency());
    }
    /**
     * Whether a ready connection may also create Payments: the Store has a verified wallet with
     * an enabled network. Until then the gateway stays hidden at checkout and the connection check
     * re-reads the Store without any reconnect.
     */
    public function payments_ready() : bool
    {
        return $this->gateway_ready() && \true === $this->repository->get()['payments_ready'];
    }
    /**
     * Whether an unpaid order may reopen the Payment it already has: the facts of
     * `payments_ready()` without the pricing currency. A Payment keeps the currency it was created
     * in, so after GiveWP or the Store changed currency (the check then reports
     * `currency_mismatch` and withdraws new checkouts) the order still reaches its Payment.
     */
    public function reopen_ready() : bool
    {
        $connection = $this->repository->get();
        return (\true === $connection['ready'] || \in_array($connection['last_err'], self::PRICING_CURRENCY_ERRS, \true)) && self::binding_ready($connection) && \true === $connection['payments_ready'];
    }
    /**
     * Whether the release, Store binding, credentials and Webhook of a validated connection are complete.
     *
     * @param array<string, mixed> $connection Stored connection.
     */
    private static function binding_ready(array $connection) : bool
    {
        return \TlyPay\GiveWp\Config\Release::complete() && \TlyPay\GiveWp\Config\Connection::ENVIRONMENT === $connection['environment'] && 'active' === $connection['store_status'] && \true === $connection['webhook_ready'] && '' !== $connection['api_key'] && '' !== $connection['endpoint_ref'] && '' !== $connection['webhook_secret'];
    }
    /**
     * Validates the Store and bootstraps this site's Endpoint if needed.
     *
     * @param array<string, mixed> $candidate Candidate connection.
     * @return array<string, mixed>
     * @throws ValidationError On invalid Store or Webhook readiness.
     */
    private function validate_connection(array $candidate) : array
    {
        if ('' === $candidate['api_key']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('api_key_required');
        }
        try {
            $store = $this->client->get_store((string) $candidate['api_key']);
        } catch (ApiError $err) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the wrapped error carries only a stable code and typed retry facts.
            throw \TlyPay\GiveWp\Config\ValidationError::from_api($err);
        }
        $this->validate_store($store);
        if ('' !== $candidate['store_ref'] && $candidate['store_ref'] !== $store['store_id']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('store_identity_mismatch');
        }
        $webhook_url = $this->webhook_url();
        $candidate['store_ref'] = (string) $store['store_id'];
        $candidate['environment'] = \TlyPay\GiveWp\Config\Connection::ENVIRONMENT;
        $candidate['display_name'] = (string) $store['display_name'];
        $candidate['primary_source_kind'] = (string) $store['primary_source']['kind'];
        $candidate['primary_source_ref'] = (string) $store['primary_source']['ref'];
        $candidate['primary_source_decimals'] = (int) $store['primary_source']['decimals'];
        $candidate['merchant_site_registrable_domain'] = null === $store['merchant_site_registrable_domain'] ? '' : $store['merchant_site_registrable_domain'];
        $candidate['store_status'] = (string) $store['status'];
        $candidate['payments_ready'] = \true === $store['payments_ready'];
        $candidate['payment_assets'] = \TlyPay\GiveWp\Config\Connection::normalize_payment_assets($store['payment_assets']) ?? array();
        if ('' === $candidate['endpoint_ref'] && '' === $candidate['webhook_secret'] && '' === $candidate['pending_webhook_secret']) {
            $candidate = $this->bootstrap_webhook($candidate, $webhook_url);
        } elseif ('' === $candidate['endpoint_ref'] || '' === $candidate['webhook_secret']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('webhook_endpoint_id_required');
        } else {
            try {
                $this->verify_webhook_secret($candidate, 'webhook_secret', 'active');
            } catch (\TlyPay\GiveWp\Config\ValidationError $err) {
                if ('webhook_secret_invalid' !== $err->public_code || '' === $candidate['pending_webhook_secret']) {
                    throw $err;
                }
                // Rotation was confirmed after this site saved the pending secret.
                $this->verify_webhook_secret($candidate, 'pending_webhook_secret', 'active');
                $candidate['webhook_secret'] = $candidate['pending_webhook_secret'];
                $candidate['pending_webhook_secret'] = '';
            }
            if ('' !== $candidate['pending_webhook_secret']) {
                $this->verify_webhook_secret($candidate, 'pending_webhook_secret', 'pending');
            }
        }
        //end if
        $candidate['webhook_ready'] = '' !== $candidate['endpoint_ref'] && '' !== $candidate['webhook_secret'];
        $candidate['ready'] = \true === $candidate['webhook_ready'];
        $candidate['validated_at'] = \time();
        $candidate['last_err'] = '';
        if (!$candidate['ready']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('webhook_not_ready');
        }
        return $candidate;
    }
    /**
     * Validates an exact Store context response.
     *
     * @param array<string, mixed> $store Store response.
     * @throws ValidationError On any mismatched Store invariant.
     */
    private function validate_store(array $store) : void
    {
        $source = \is_array($store['primary_source'] ?? null) ? $store['primary_source'] : array();
        foreach (array('store_id', 'display_name', 'status') as $field) {
            if (!\is_string($store[$field] ?? null)) {
                throw new \TlyPay\GiveWp\Config\ValidationError('invalid_store_context');
            }
        }
        if (null !== ($store['merchant_site_registrable_domain'] ?? null) && !\is_string($store['merchant_site_registrable_domain'])) {
            throw new \TlyPay\GiveWp\Config\ValidationError('invalid_store_context');
        }
        if (!\is_bool($store['payments_ready'] ?? null)) {
            throw new \TlyPay\GiveWp\Config\ValidationError('invalid_store_context');
        }
        if (null === \TlyPay\GiveWp\Config\Connection::normalize_payment_assets($store['payment_assets'] ?? null)) {
            throw new \TlyPay\GiveWp\Config\ValidationError('invalid_store_context');
        }
        if (!\is_string($source['kind'] ?? null) || !\is_string($source['ref'] ?? null) || !\is_int($source['decimals'] ?? null)) {
            throw new \TlyPay\GiveWp\Config\ValidationError('invalid_store_context');
        }
        if ('active' !== $store['status']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('store_inactive');
        }
        if ('fiat' !== $source['kind']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('fiat_required');
        }
        if (\strtoupper($source['ref']) !== \strtoupper(give_get_currency())) {
            throw new \TlyPay\GiveWp\Config\ValidationError('currency_mismatch');
        }
    }
    /**
     * Verifies one active or pending Secret against the configured Endpoint.
     *
     * @param array<string, mixed> $candidate    Candidate connection.
     * @param string               $field        Secret field.
     * @param string               $expected_kind Expected Secret kind.
     * @throws ValidationError On scope, ownership, Secret, status, or response mismatch.
     */
    private function verify_webhook_secret(array $candidate, string $field, string $expected_kind) : void
    {
        try {
            $result = $this->client->verify_webhook_binding((string) $candidate['api_key'], (string) $candidate['endpoint_ref'], (string) $candidate[$field]);
        } catch (ApiError $err) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the wrapped error carries only a stable code and typed retry facts.
            throw \TlyPay\GiveWp\Config\ValidationError::from_api($err, 'not_found' === $err->public_code ? 'webhook_endpoint_mismatch' : null);
        }
        if (!Client::has_fields($result, array('resource_id', 'secret_kind', 'status')) || !\is_string($result['resource_id']) || !\hash_equals((string) $candidate['endpoint_ref'], $result['resource_id']) || !\is_string($result['status']) || !\is_string($result['secret_kind']) || $expected_kind !== $result['secret_kind']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('invalid_webhook_binding');
        }
        if ('active' !== $result['status']) {
            throw new \TlyPay\GiveWp\Config\ValidationError('webhook_endpoint_inactive');
        }
    }
    /**
     * Returns the dedicated HTTPS, query-free REST URL required by Endpoint validation.
     *
     * @throws ValidationError When the site is not served over HTTPS or pretty REST routing is off.
     */
    private function webhook_url() : string
    {
        $url = get_rest_url(null, 'tlypay-givewp/v1/webhook');
        $parts = wp_parse_url($url);
        if (!\is_array($parts) || 'https' !== ($parts['scheme'] ?? '')) {
            throw new \TlyPay\GiveWp\Config\ValidationError('https_required');
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new \TlyPay\GiveWp\Config\ValidationError('webhook_route_invalid');
        }
        $path = \is_string($parts['path'] ?? null) ? $parts['path'] : '';
        if (!\str_ends_with(\rtrim($path, '/'), '/wp-json/tlypay-givewp/v1/webhook')) {
            throw new \TlyPay\GiveWp\Config\ValidationError('webhook_route_invalid');
        }
        return $url;
    }
    /**
     * Bootstraps this site's Endpoint; Core creates it or rotates the Secret of the one for this URL.
     *
     * Every attempt uses a fresh Idempotency-Key. A replay outside Core's recovery window returns only
     * the resource ID, so the request is repeated once with a new key to obtain a usable Secret.
     *
     * @param array<string, mixed> $candidate   Candidate connection.
     * @param string               $webhook_url Exact query-free REST URL.
     * @return array<string, mixed>
     * @throws ValidationError On bootstrap failure or invalid response.
     */
    private function bootstrap_webhook(array $candidate, string $webhook_url) : array
    {
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $result = $this->client->bootstrap_webhook((string) $candidate['api_key'], $webhook_url, 'give_' . \bin2hex(\random_bytes(24)));
            } catch (ApiError $err) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the wrapped error carries only a stable code and typed retry facts.
                throw \TlyPay\GiveWp\Config\ValidationError::from_api($err);
            }
            if (!\is_string($result['resource_id'] ?? null) || !$this->webhook_endpoint_id_is_valid($result['resource_id'])) {
                throw new \TlyPay\GiveWp\Config\ValidationError('invalid_webhook_response');
            }
            if (null === ($result['secret'] ?? null)) {
                continue;
            }
            if (!\is_string($result['secret']) || !\str_starts_with($result['secret'], 'whsec_') || \strlen($result['secret']) < 32) {
                throw new \TlyPay\GiveWp\Config\ValidationError('invalid_webhook_response');
            }
            $candidate['endpoint_ref'] = $result['resource_id'];
            $candidate['webhook_secret'] = $result['secret'];
            $candidate['pending_webhook_secret'] = '';
            return $candidate;
        }
        //end for
        throw new \TlyPay\GiveWp\Config\ValidationError('invalid_webhook_response');
    }
    /**
     * Validates Secret and Endpoint shapes without logging their values.
     *
     * @param array<string, mixed> $candidate Candidate connection.
     * @throws ValidationError On invalid API Key or Webhook Secret shape.
     */
    private function validate_secret_shapes(array $candidate) : void
    {
        $key = (string) $candidate['api_key'];
        if ('' !== $key && (41 !== \strlen($key) || !\str_starts_with($key, 'tly_live_'))) {
            throw new \TlyPay\GiveWp\Config\ValidationError('invalid_api_key');
        }
        $webhook_endpoint_id = (string) $candidate['endpoint_ref'];
        if ('' !== $webhook_endpoint_id && !$this->webhook_endpoint_id_is_valid($webhook_endpoint_id)) {
            throw new \TlyPay\GiveWp\Config\ValidationError('invalid_webhook_endpoint_id');
        }
        foreach (array('webhook_secret', 'pending_webhook_secret') as $field) {
            $secret = (string) $candidate[$field];
            if ('' !== $secret && (!\str_starts_with($secret, 'whsec_') || \strlen($secret) < 32)) {
                throw new \TlyPay\GiveWp\Config\ValidationError('invalid_webhook_secret');
            }
        }
        if ('' !== $candidate['pending_webhook_secret'] && \hash_equals((string) $candidate['webhook_secret'], (string) $candidate['pending_webhook_secret'])) {
            throw new \TlyPay\GiveWp\Config\ValidationError('duplicate_webhook_secret');
        }
    }
    /**
     * Validates the frozen Webhook Endpoint resource ID shape.
     *
     * @param string $webhook_endpoint_id Endpoint resource ID.
     */
    private function webhook_endpoint_id_is_valid(string $webhook_endpoint_id) : bool
    {
        return 1 === \preg_match('/^w[0-9a-z]{16}e$/', $webhook_endpoint_id);
    }
}

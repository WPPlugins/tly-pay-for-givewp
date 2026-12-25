<?php

/**
 * Minimal TLY Pay Public API client using the WordPress HTTP API.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Api;

use TlyPay\GiveWp\Config\Release;
/**
 * Implements the frozen Live Public API contracts.
 */
final class Client
{
    public const REQUEST_TIMEOUT_SECS = 20;
    private const MAX_RESPONSE_BYTES = 65536;
    /**
     * Exchanges a one-time authorization code using the WordPress-held PKCE verifier.
     *
     * @param string $code Authorization code.
     * @param string $verifier Private PKCE verifier.
     * @param string $redirect_uri Exact registered callback.
     * @param string $existing_api_key Current credential, reused only when still authorized.
     * @return array<string, mixed>
     * @throws Error When the credential response is incomplete.
     */
    public function exchange_connection(string $code, string $verifier, string $redirect_uri, string $existing_api_key) : array
    {
        $credentials = $this->request_json('POST', '/v1/plugins/givewp/exchange', '', array('code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => $redirect_uri, 'existing_api_key' => $existing_api_key));
        foreach (array('api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret') as $field) {
            if (!\is_string($credentials[$field] ?? null) || 'pending_webhook_secret' !== $field && '' === $credentials[$field]) {
                throw new \TlyPay\GiveWp\Api\Error('invalid_response', \false);
            }
        }
        return $credentials;
    }
    /**
     * Reads the Store bound to a Live API Key.
     *
     * @param string $api_key Live API Key.
     * @return array<string, mixed>
     * @throws Error On transport, status, or response-shape failure.
     */
    public function get_store(string $api_key) : array
    {
        return $this->request_json('GET', '/v1/store', $api_key);
    }
    /**
     * Creates or recovers a Live Payment with the persisted request and key.
     *
     * @param string               $api_key Live API Key.
     * @param array<string, mixed> $request Exact creation body.
     * @param string               $idempotency_key Persisted creation key.
     * @param int|null             $timeout_secs Shorter request timeout, for a caller with its own deadline.
     * @return array{payment_id: string}
     * @throws Error On transport, status, or response-shape failure.
     */
    public function create_payment(string $api_key, array $request, string $idempotency_key, ?int $timeout_secs = null) : array
    {
        $response = $this->request_json('POST', '/v1/payments', $api_key, $request, $idempotency_key, $timeout_secs);
        $id = $response['payment_id'] ?? null;
        if (!\is_string($id) || !self::payment_id_is_valid($id)) {
            throw new \TlyPay\GiveWp\Api\Error('invalid_payment_response', \false);
        }
        return array('payment_id' => $id);
    }
    /**
     * Reads and strictly validates one authoritative Payment.
     *
     * @param string $api_key     Store API Key.
     * @param string $payment_id Public Payment ID.
     * @return array<string, mixed>
     * @throws Error On transport, status, or response-shape failure.
     */
    public function get_payment(string $api_key, string $payment_id) : array
    {
        return $this->read_payment('GET', '/v1/payments/' . \rawurlencode($payment_id), $api_key, $payment_id);
    }
    /**
     * Requests unpaid cancellation and validates the complete authoritative response.
     *
     * @param string $api_key     Store API Key.
     * @param string $payment_id Public Payment ID.
     * @return array<string, mixed>
     * @throws Error On transport, status, or response-shape failure.
     */
    public function cancel_payment(string $api_key, string $payment_id) : array
    {
        return $this->read_payment('POST', '/v1/payments/' . \rawurlencode($payment_id) . '/cancel', $api_key, $payment_id);
    }
    /**
     * Reads an authoritative Payment, validating required fields and ignoring additional ones.
     *
     * @param string $method      HTTP method.
     * @param string $path        Public API path.
     * @param string $api_key     Store API Key.
     * @param string $payment_id Public Payment ID.
     * @return array<string, mixed>
     * @throws Error On status or response-shape failure.
     */
    private function read_payment(string $method, string $path, string $api_key, string $payment_id) : array
    {
        if (!self::payment_id_is_valid($payment_id)) {
            throw new \TlyPay\GiveWp\Api\Error('invalid_payment_id', \false);
        }
        $response = $this->request_json($method, $path, $api_key);
        if (!self::has_fields($response, array('payment_id', 'order_ref', 'status', 'status_version', 'source_amount', 'created_at', 'activated_at', 'payment_expires_at', 'updated_at')) || $payment_id !== $response['payment_id'] || null !== $response['order_ref'] && !\is_string($response['order_ref']) || !self::status_is_valid_value($response['status']) || !\is_int($response['status_version']) || $response['status_version'] < 1 || !self::source_amount_is_valid_value($response['source_amount']) || !self::timestamp_is_valid_value($response['created_at']) || null !== $response['activated_at'] && !self::timestamp_is_valid_value($response['activated_at']) || !self::timestamp_is_valid_value($response['payment_expires_at']) || !self::timestamp_is_valid_value($response['updated_at'])) {
            throw new \TlyPay\GiveWp\Api\Error('invalid_payment_response', \false);
        }
        return $response;
    }
    /**
     * Validates the registered Payment resource ID shape.
     *
     * @param string $payment_id Public Payment ID.
     */
    public static function payment_id_is_valid(string $payment_id) : bool
    {
        return 1 === \preg_match('/\\Ac[0-9a-z]{20}o\\z/D', $payment_id);
    }
    /**
     * Validates a mixed Payment ID value.
     *
     * @param mixed $value Candidate value.
     */
    public static function payment_id_is_valid_value(mixed $value) : bool
    {
        return \is_string($value) && self::payment_id_is_valid($value);
    }
    /**
     * Validates a mixed Payment status value.
     *
     * @param mixed $value Candidate value.
     */
    public static function status_is_valid_value(mixed $value) : bool
    {
        return \is_string($value) && \in_array($value, array('open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required'), \true);
    }
    /**
     * Checks that every required key is present; additional keys are ignored for forward compatibility.
     *
     * @param array<mixed>       $value  Decoded object.
     * @param array<int, string> $fields Required keys.
     */
    public static function has_fields(array $value, array $fields) : bool
    {
        foreach ($fields as $field) {
            if (!\array_key_exists($field, $value)) {
                return \false;
            }
        }
        return \true;
    }
    /**
     * Validates the required fields of a Payment Core source amount.
     *
     * @param mixed $value Candidate value.
     */
    public static function source_amount_is_valid_value(mixed $value) : bool
    {
        if (!\is_array($value)) {
            return \false;
        }
        if ('fiat' === ($value['kind'] ?? null)) {
            return self::has_fields($value, array('currency', 'amount_raw', 'decimals')) && \is_string($value['currency']) && '' !== $value['currency'] && self::raw_amount_is_valid($value['amount_raw']) && \is_int($value['decimals']) && $value['decimals'] >= 0;
        }
        if ('crypto' === ($value['kind'] ?? null)) {
            return self::has_fields($value, array('pricing_ref', 'amount_raw', 'decimals')) && \is_string($value['pricing_ref']) && '' !== $value['pricing_ref'] && self::raw_amount_is_valid($value['amount_raw']) && \is_int($value['decimals']) && $value['decimals'] >= 0;
        }
        return \false;
    }
    /**
     * Validates a canonical nonnegative raw amount.
     *
     * @param mixed $value Candidate value.
     */
    private static function raw_amount_is_valid(mixed $value) : bool
    {
        return \is_string($value) && 1 === \preg_match('/\\A(?:0|[1-9][0-9]*)\\z/D', $value);
    }
    /**
     * Validates an RFC 3339 timestamp.
     *
     * @param mixed $value Candidate value.
     */
    public static function timestamp_is_valid_value(mixed $value) : bool
    {
        if (!\is_string($value) || 1 !== \preg_match('/\\A(\\d{4})-(\\d{2})-(\\d{2})T(\\d{2}):(\\d{2}):(\\d{2})(?:\\.\\d+)?(?:Z|([+-])(\\d{2}):(\\d{2}))\\z/D', $value, $parts)) {
            return \false;
        }
        return \checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59 && (!isset($parts[8]) || (int) $parts[8] <= 23 && (int) $parts[9] <= 59);
    }
    /**
     * Creates this site's Webhook Endpoint or rotates the Secret of the existing one for the URL.
     *
     * @param string $api_key         Live API Key.
     * @param string $url             Exact WordPress REST Endpoint URL.
     * @param string $idempotency_key Fresh key for one bootstrap intent.
     * @return array<string, mixed>
     * @throws Error On transport, status, or response-shape failure.
     */
    public function bootstrap_webhook(string $api_key, string $url, string $idempotency_key) : array
    {
        return $this->request_json('POST', '/v1/webhook-endpoints', $api_key, array('url' => $url), $idempotency_key);
    }
    /**
     * Verifies that an Endpoint ID and Secret belong to the API Key Store.
     *
     * @param string $api_key      Live API Key.
     * @param string $webhook_endpoint_id Webhook Endpoint ID.
     * @param string $secret       Active or pending Webhook Secret.
     * @return array<string, mixed>
     * @throws Error On transport, status, or response-shape failure.
     */
    public function verify_webhook_binding(string $api_key, string $webhook_endpoint_id, string $secret) : array
    {
        return $this->request_json('POST', '/v1/webhook-endpoints/' . \rawurlencode($webhook_endpoint_id) . '/verify', $api_key, array('secret' => $secret));
    }
    /**
     * Synchronizes signing secrets or acknowledges their durable local installation.
     *
     * @param string $api_key Authorized Store credential.
     * @param string $endpoint_ref Bound notification endpoint.
     * @param string $url Exact local notification URL.
     * @param string $secret Previously installed or newly saved signing secret.
     * @param bool   $acknowledge Whether local persistence has succeeded.
     * @return array<string, mixed>
     */
    public function synchronize_connection(string $api_key, string $endpoint_ref, string $url, string $secret, bool $acknowledge) : array
    {
        return $this->request_json('POST', '/v1/plugins/givewp/connection', $api_key, array('webhook_endpoint_id' => $endpoint_ref, 'webhook_url' => $url, 'secret' => $secret, 'acknowledge' => $acknowledge));
    }
    /**
     * Sends and decodes one JSON request.
     *
     * @param string                    $method          HTTP method.
     * @param string                    $path            Public API path.
     * @param string                    $api_key         Live API Key.
     * @param array<string, mixed>|null $body            Request body.
     * @param string|null               $idempotency_key Optional idempotency key.
     * @param int|null                  $timeout_secs Request timeout below the default, when given.
     * @return array<string, mixed>
     * @throws Error On an incomplete installation, transport, status, or response-shape failure.
     */
    private function request_json(string $method, string $path, string $api_key, ?array $body = null, ?string $idempotency_key = null, ?int $timeout_secs = null) : array
    {
        $origin = Release::api_origin();
        if ('' === $origin) {
            throw new \TlyPay\GiveWp\Api\Error('connection_unavailable', \false);
        }
        $headers = array('Accept' => 'application/json', 'User-Agent' => $this->user_agent());
        if ('' !== $api_key) {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }
        $args = array('method' => $method, 'timeout' => null === $timeout_secs ? self::REQUEST_TIMEOUT_SECS : \max(1, \min(self::REQUEST_TIMEOUT_SECS, $timeout_secs)), 'redirection' => 0, 'limit_response_size' => self::MAX_RESPONSE_BYTES, 'headers' => $headers);
        if (null !== $body) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body, \JSON_UNESCAPED_SLASHES);
        }
        if (null !== $idempotency_key) {
            $args['headers']['Idempotency-Key'] = $idempotency_key;
        }
        $response = wp_remote_request($origin . $path, $args);
        if (is_wp_error($response)) {
            throw new \TlyPay\GiveWp\Api\Error('upstream_unavailable', \true);
        }
        $status = wp_remote_retrieve_response_code($response);
        $retryable = \in_array($status, array(408, 425, 429), \true) || $status >= 500;
        $retry_after = $retryable ? self::retry_after_secs(wp_remote_retrieve_header($response, 'retry-after')) : null;
        $decoded = \json_decode(wp_remote_retrieve_body($response), \true);
        if (!\is_array($decoded)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the arguments are a stable code and typed retry facts.
            throw new \TlyPay\GiveWp\Api\Error('invalid_response', $retryable, $status, $retry_after);
        }
        if ($status < 200 || $status >= 300) {
            $code = \is_string($decoded['err'] ?? null) ? $decoded['err'] : 'request_failed';
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the upstream code is stored and displayed through escaping functions.
            throw new \TlyPay\GiveWp\Api\Error($code, $retryable, $status, $retry_after);
        }
        return $decoded;
    }
    /**
     * Reads a `Retry-After` header as a nonnegative delay; unparseable values are ignored.
     *
     * @param mixed $header Header value: delay seconds or an HTTP-date.
     */
    public static function retry_after_secs(mixed $header) : ?int
    {
        if (!\is_string($header) || '' === \trim($header)) {
            return null;
        }
        $header = \trim($header);
        if (1 === \preg_match('/\\A[0-9]{1,9}\\z/D', $header)) {
            return (int) $header;
        }
        $at = \strtotime($header);
        return \false === $at ? null : \max(0, $at - \time());
    }
    /**
     * Uses the same WordPress-style User-Agent verified in Slice 0.
     */
    private function user_agent() : string
    {
        return 'WordPress/' . get_bloginfo('version') . '; ' . home_url('/');
    }
}

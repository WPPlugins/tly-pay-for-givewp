<?php

/**
 * Creates or recovers one Payment from a durable GiveWP order intent.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use Give\Donations\Models\Donation;
use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Config\ClientRef;
use TlyPay\GiveWp\Config\Repository;
use TlyPay\GiveWp\Config\Service;
/**
 * Retries ambiguous outcomes without rotating the attempt or idempotency key.
 *
 * An intent is `creating` until Core returns its Payment (`bound`) or definitively rejects it (`failed`).
 */
final class CreationService
{
    /**
     * Binds persistence and the Live client.
     *
     * @param PaymentRepository    $payments Durable intents.
     * @param Repository           $connection_repository Active connection repository.
     * @param Client               $client  Public API client.
     * @param ActionProcessor|null $actions Background action coordinator.
     */
    public function __construct(private readonly \TlyPay\GiveWp\Checkout\PaymentRepository $payments, private readonly Repository $connection_repository, private readonly Client $client, private readonly ?\TlyPay\GiveWp\Checkout\ActionProcessor $actions = null)
    {
    }
    /**
     * Validates the final order and returns its persisted Payment association.
     *
     * The visible donation number, GiveWP receipt URL and optional checkout origin are stored
     * with the first creation request. A later retry uses the same request body and key.
     *
     * A Payment keeps the currency and precision it was created in. An intent bound to, or still
     * creating, its Payment is rebuilt at its own precision and must match its stored body and
     * Store, whatever the Store's current pricing currency. A new donation requires the current currency.
     *
     * @param \Give\Donations\Models\Donation $order    GiveWP order after totals calculation.
     * @param bool                            $embedded Whether the Widget opens on the checkout page for a new intent.
     * @return array<string, mixed>
     * @throws Error When checkout is unavailable, the intent changed, or I/O fails.
     */
    public function create(\Give\Donations\Models\Donation $order, bool $embedded = \false) : array
    {
        if ((int) $order->id <= 0 || !$order->type->isSingle() || !$order->status->isPending() || 'tlypay_givewp' !== $order->gatewayId) {
            throw new Error('order_not_payable', \false);
        }
        $this->payments->install();
        $existing = $this->payments->find_by_order((int) $order->id);
        $service = new Service($this->connection_repository, $this->client);
        $profile = $this->connection_repository->connection();
        if (null !== $existing && (!self::reusable($existing) || !$this->may_create($existing))) {
            throw new Error('order_not_payable', \false);
        }
        if (null !== $existing) {
            if (!$service->payments_ready() && !$service->reopen_ready()) {
                throw new Error('gateway_not_ready', \false);
            }
            $decimals = (int) $existing['source_decimals'];
        } else {
            if (!$service->payments_ready()) {
                throw new Error('gateway_not_ready', \false);
            }
            if ($order->amount->getCurrency()->getCode() !== $profile['primary_source_ref'] || !\is_int($profile['primary_source_decimals'])) {
                throw new Error('order_currency_mismatch', \false);
            }
            $decimals = $profile['primary_source_decimals'];
        }
        $order_ref = (string) give_get_payment_number($order->id);
        $return_url = \Give\Helpers\Form\Utils::isV3Form($order->formId) ? (new \Give\DonationForms\Actions\GenerateDonationConfirmationReceiptViewRouteUrl())($order->purchaseKey) : add_query_arg('donation_id', $order->id, give_get_success_page_url());
        if (null !== $existing) {
            $embedded = self::embedded_intent($existing);
            $return_url = self::stored_return_url($existing);
            $order_ref = \is_string($existing['order_ref'] ?? null) && '' !== $existing['order_ref'] ? $existing['order_ref'] : $order_ref;
        }
        $request = array('order_ref' => $order_ref, 'source_amount' => array('kind' => 'fiat', 'currency' => $order->amount->getCurrency()->getCode(), 'amount_raw' => \TlyPay\GiveWp\Checkout\Amount::to_raw($order->amount->formatToDecimal(), $decimals)), 'client_ref' => ClientRef::ensure());
        if ($embedded) {
            $request['checkout_origin'] = self::site_origin();
        }
        // TLY Pay accepts only an HTTPS return page; a Hosted Payment without one only loses the button back.
        if (null !== $return_url && ($embedded || \str_starts_with($return_url, 'https://'))) {
            $request['return_url'] = $return_url;
        }
        $intent = $this->payments->establish((int) $order->id, (string) $profile['store_ref'], $decimals, $request);
        if (null !== $intent['payment_id']) {
            $this->schedule(static fn(\TlyPay\GiveWp\Checkout\ActionProcessor $actions) => $actions->schedule_recovery((int) $order->id));
            return $intent;
        }
        if (!self::creating($intent) || !$this->may_create($intent)) {
            throw new Error('order_not_payable', \false);
        }
        try {
            $association = $this->submit((int) $order->id, $intent, (string) $profile['api_key']);
        } catch (Error $err) {
            if ($err->retryable) {
                // The outcome is unknown: replay the same request once the recovery delay has passed.
                $retry_after = $err->retry_after_secs;
                $this->schedule(static fn(\TlyPay\GiveWp\Checkout\ActionProcessor $actions) => $actions->schedule_creation_replay((int) $order->id, $retry_after));
            }
            throw $err;
        }
        $this->schedule(static fn(\TlyPay\GiveWp\Checkout\ActionProcessor $actions) => $actions->schedule_recovery((int) $order->id));
        return $association;
    }
    /**
     * Schedules follow-up work without failing the caller: the intent row keeps the action required,
     * so the hourly repair schedules it when the scheduler is unavailable now.
     *
     * @param callable(ActionProcessor): void $request Scheduling request.
     */
    private function schedule(callable $request) : void
    {
        try {
            $request($this->actions());
        } catch (\Throwable) {
            return;
        }
    }
    /**
     * Replays the original creation of a `creating` intent with its stored key and body.
     *
     * @param array<string, mixed> $intent           Durable intent row.
     * @param int|null             $timeout_secs     Shorter request timeout, for a caller with its own deadline.
     * @param int|null             $retry_after_secs Set to the wait the API announced when the outcome stays pending.
     * @return string `bound`, `pending` while the outcome stays unknown, `unavailable` while the
     *                intent's Store is not connected or rejects its credentials (`401`/`403`), `stopped` after cancellation or deletion, or `failed`.
     */
    public function replay(array $intent, ?int $timeout_secs = null, ?int &$retry_after_secs = null) : string
    {
        $intent = $this->payments->find_by_order((int) $intent['order_id']);
        if (null === $intent) {
            return 'failed';
        }
        if (!self::creating($intent)) {
            return null === $intent['payment_id'] ? 'failed' : 'bound';
        }
        if (!$this->may_create($intent)) {
            if (empty($intent['cancel_required'])) {
                $this->actions()->request_cancel((int) $intent['order_id']);
            }
            return 'stopped';
        }
        $order_id = (int) $intent['order_id'];
        $connection = $this->connection_repository->get();
        try {
            if ('' === $connection['store_ref'] || '' === $connection['api_key']) {
                return 'unavailable';
            }
            if ($connection['store_ref'] !== $intent['store_ref']) {
                // The original Store can still resolve this exact request when it reconnects.
                return 'unavailable';
            }
            $this->submit($order_id, $intent, (string) $connection['api_key'], $timeout_secs);
        } catch (Error $err) {
            $retry_after_secs = $err->retry_after_secs;
            if (\in_array($err->http_status, array(401, 403), \true)) {
                return 'unavailable';
            }
            return $err->retryable ? 'pending' : 'failed';
        }
        $this->schedule(static fn(\TlyPay\GiveWp\Checkout\ActionProcessor $actions) => $actions->schedule_recovery($order_id));
        return 'bound';
    }
    /**
     * Replays the `creating` intents of one Store created with one order number, newest first and
     * in batches, until one binds the given Payment or the time budget ends.
     *
     * Every replay gets only the time left, so the whole call stays within the budget.
     *
     * @param string                   $order_ref   Order number of the Payment.
     * @param string                   $store_ref   Connected Store ID.
     * @param string                   $payment_id  Payment to bind.
     * @param int                      $budget_secs Time budget of all replays together.
     * @param (callable(): float)|null $timer   Monotonic seconds; microtime when omitted.
     * @return string `bound`, `pending` when every intent was tried but an outcome stays unknown,
     *                `unfinished` when the budget ended before every intent was tried, `unavailable`
     *                when the Store's credentials are missing or rejected, or `none`.
     * @throws Error When Payment storage is unavailable.
     */
    public function bind_by_order_ref(string $order_ref, string $store_ref, string $payment_id, int $budget_secs, ?callable $timer = null) : string
    {
        $timer = $timer ?? static fn(): float => \microtime(\true);
        $deadline = $timer() + $budget_secs;
        $pending = \false;
        $before = 0;
        do {
            $batch = $this->payments->creating_by_order_ref($order_ref, $store_ref, $before);
            $full = \count($batch) >= \TlyPay\GiveWp\Checkout\PaymentRepository::ORDER_REF_BATCH;
            foreach ($batch as $intent) {
                $remaining = (int) \floor($deadline - $timer());
                if ($remaining < 1) {
                    return 'unfinished';
                }
                $outcome = $this->replay($intent, $remaining);
                if ('unavailable' === $outcome) {
                    return 'unavailable';
                }
                $pending = \in_array($outcome, array('pending', 'stopped'), \true) || $pending;
                if (null !== $this->payments->find_by_payment($payment_id)) {
                    return 'bound';
                }
                $before = (int) ($intent['id'] ?? 0);
            }
        } while ($full && $before > 0);
        if (null !== $this->payments->find_by_payment($payment_id)) {
            return 'bound';
        }
        return $pending ? 'pending' : 'none';
    }
    /**
     * Whether an intent was created for the embedded Widget.
     *
     * @param array<string, mixed> $intent Durable intent row.
     */
    public static function embedded_intent(array $intent) : bool
    {
        $body = \json_decode((string) ($intent['request_json'] ?? ''), \true);
        return \is_array($body) && \is_string($body['checkout_origin'] ?? null);
    }
    /**
     * The `return_url` an intent was created with; Hosted intents stored before the Hosted page
     * offered a way back carry none.
     *
     * @param array<string, mixed> $intent Durable intent row.
     */
    private static function stored_return_url(array $intent) : ?string
    {
        $body = \json_decode((string) ($intent['request_json'] ?? ''), \true);
        return \is_array($body) && \is_string($body['return_url'] ?? null) ? $body['return_url'] : null;
    }
    /**
     * Returns this site's HTTPS origin, which the Widget may open the Payment from.
     *
     * @throws Error When the site address is not HTTPS, which the connection already requires.
     */
    private static function site_origin() : string
    {
        $parts = wp_parse_url(home_url('/'));
        if (!\is_array($parts) || 'https' !== ($parts['scheme'] ?? '') || !\is_string($parts['host'] ?? null)) {
            throw new Error('checkout_origin_unavailable', \false);
        }
        return 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
    /**
     * Whether an intent has neither a Payment nor a definitive rejection.
     *
     * @param array<string, mixed> $intent Durable intent row.
     */
    public static function creating(array $intent) : bool
    {
        return \array_key_exists('payment_id', $intent) && null === $intent['payment_id'] && null === ($intent['creation_err'] ?? null);
    }
    /**
     * Whether an intent is bound to its Payment or still creating it, so the buyer reopens that
     * Payment instead of starting a new one; a definitively rejected intent never reached Core.
     *
     * @param array<string, mixed> $intent Durable intent row.
     */
    public static function reusable(array $intent) : bool
    {
        return null !== ($intent['payment_id'] ?? null) || self::creating($intent);
    }
    /**
     * Sends the stored request and binds the returned Payment.
     *
     * Ambiguous outcomes leave the intent `creating`; definitive rejections end it.
     *
     * @param int                  $order_id GiveWP order ID.
     * @param array<string, mixed> $intent   Durable intent row.
     * @param string               $api_key  Store API Key.
     * @param int|null             $timeout_secs Shorter request timeout, when given.
     * @return array<string, mixed>
     * @throws Error On any outcome other than a bound Payment.
     */
    private function submit(int $order_id, array $intent, string $api_key, ?int $timeout_secs = null) : array
    {
        $persisted = \json_decode((string) $intent['request_json'], \true);
        if (!\is_array($persisted)) {
            throw new Error('invalid_creation_intent', \false);
        }
        try {
            $created = $this->client->create_payment($api_key, $persisted, (string) $intent['idempotency_key'], $timeout_secs);
        } catch (Error $err) {
            if (!self::definitive($err)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the arguments are a stable code and typed retry facts.
                throw new Error($err->public_code, \true, $err->http_status, $err->retry_after_secs);
            }
            $this->payments->fail_creation($order_id, \substr($err->public_code, 0, 64));
            $this->end_rejected_donation($order_id);
            if (409 === $err->http_status) {
                self::log(\sprintf('Payment creation for order %d was rejected as an idempotency conflict; the stored request differs from the one first sent.', $order_id));
            }
            if (400 === $err->http_status && 'invalid_request' === $err->public_code) {
                $this->check_connection_early();
            }
            throw $err;
        }
        try {
            return $this->payments->associate($order_id, (string) $intent['request_hash'], $created['payment_id']);
        } catch (Error $err) {
            if ('payment_association_conflict' === $err->public_code) {
                self::log(\sprintf('Order %d is already bound to another Payment.', $order_id));
            }
            throw $err;
        }
    }
    /**
     * A pending checkout can only create a Payment while its donation still exists.
     *
     * @param array<string,mixed> $intent Durable intent.
     */
    private function may_create(array $intent) : bool
    {
        $donation = Donation::find((int) $intent['order_id']);
        return empty($intent['cancel_required']) && $donation && \TlyPay\GiveWp\Checkout\Gateway::ID === $donation->gatewayId && $donation->status->isPending();
    }
    /**
     * Apply a definitive rejection, including one saved before a crash or upgrade.
     *
     * @param int $order_id Donation ID.
     */
    public function end_rejected_donation(int $order_id) : void
    {
        $row = $this->payments->find_by_order($order_id);
        $donation = Donation::find($order_id);
        if (null !== $row && null === $row['payment_id'] && null !== $row['creation_err'] && $donation && \TlyPay\GiveWp\Checkout\Gateway::ID === $donation->gatewayId && $donation->status->isPending()) {
            give_update_payment_status($order_id, 'failed');
        }
    }
    /**
     * Whether Core definitively rejected the request without storing a Payment under its key.
     *
     * Lost responses, 401/403 connection problems, 408, 425, 429 and 5xx stay ambiguous.
     *
     * @param Error $err Client failure.
     */
    private static function definitive(Error $err) : bool
    {
        $code = $err->http_status;
        return null !== $code && $code >= 400 && $code < 500 && !\in_array($code, array(401, 403, 408, 425, 429), \true);
    }
    /**
     * Asks for one connection check soon after Core rejected a new Payment as invalid.
     *
     * Core answers `400 invalid_request` when the request no longer fits the Store, above all a
     * source currency that differs from the Store's current pricing currency. The check then
     * withdraws TLY Pay from new checkouts instead of offering it until the hourly run; a pending
     * check due by then is reused. Scheduling is best effort and never replaces the rejection.
     */
    private function check_connection_early() : void
    {
        try {
            (new Service($this->connection_repository, $this->client))->schedule_early_check();
        } catch (\Throwable) {
            // The recurring hourly check still runs.
            return;
        }
    }
    /**
     * Records one warning in the GiveWP log.
     *
     * @param string $msg Message without credentials.
     */
    private static function log(string $msg) : void
    {
        \Give\Log\Log::warning($msg);
    }
    /** Returns the shared background action coordinator. */
    private function actions() : \TlyPay\GiveWp\Checkout\ActionProcessor
    {
        return $this->actions ?? new \TlyPay\GiveWp\Checkout\ActionProcessor(null, $this->payments, $this->connection_repository, $this->client);
    }
}

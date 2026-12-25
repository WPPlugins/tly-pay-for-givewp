<?php

/**
 * Authoritative Payment to GiveWP synchronization.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Config\Repository;
/**
 * Claims versions durably and applies canonical GiveWP lifecycle effects.
 */
final class PaymentSynchronizer
{
    /** Outcome of a Payment whose Store is not the connected one, or of a site without a connection. */
    public const CONNECTION_UNAVAILABLE = 'payment_connection_unavailable';
    private const CLAIM_LEASE_SECS = 300;
    /** Time for the creation replays one background run spends on an unbound Payment. */
    private const REPLAY_BUDGET_SECS = 60;
    /**
     * Callable GiveWP order reader.
     *
     * @var callable(int): mixed
     */
    private $order_loader;
    /**
     * Internal order note reader.
     *
     * @var callable(int): array<int, string>
     */
    private $note_reader;
    /**
     * Current Unix time provider.
     *
     * @var callable(): int
     */
    private $clock;
    /**
     * Binds durable state, API access, and GiveWP facts.
     *
     * @param PaymentRepository                      $payments    Durable Payment associations.
     * @param Repository                             $connection_repository     Stored active connection.
     * @param Client                                 $client       Public API client.
     * @param callable(int): mixed|null              $order_loader Optional GiveWP order reader.
     * @param callable(int): array<int, string>|null $note_reader Optional internal note reader.
     * @param callable(): int|null                   $clock        Current Unix time provider.
     */
    public function __construct(private readonly \TlyPay\GiveWp\Checkout\PaymentRepository $payments, private readonly Repository $connection_repository, private readonly Client $client, ?callable $order_loader = null, ?callable $note_reader = null, ?callable $clock = null)
    {
        $this->order_loader = $order_loader ?? static fn(int $order_id): mixed => \Give\Donations\Models\Donation::find($order_id);
        $this->note_reader = $note_reader ?? static function (int $order_id) : array {
            $notes = give_get_payment_notes($order_id);
            return \array_values(\array_map(static fn(object $note): string => (string) $note->comment_content, $notes));
        };
        $this->clock = $clock ?? static fn(): int => \time();
    }
    /**
     * Synchronizes the authoritative Payment referenced by one Inbox row.
     *
     * @param array<string, mixed> $event Inbox row.
     * @throws Error On invalid authority, persistence, or GiveWP transition failure.
     */
    public function synchronize(array $event) : string
    {
        $payment_id = (string) ($event['payment_id'] ?? '');
        $association = $this->payments->find_by_payment($payment_id) ?? $this->bind_by_replay($event, $payment_id);
        $payment = $this->read_authority($event, $association);
        return $this->apply_authority($event, $association, $payment);
    }
    /**
     * Continues the creation replays a Webhook stored this event for, when its time budget ended
     * before every `creating` intent with the event's order number was tried.
     *
     * The Payment is read with the connected Store's API Key first. TLY Pay reads Payments per Store,
     * so the read succeeds only while the Store the event belongs to is connected; with no
     * connection, another Store connected (`404`) or rejected credentials (`401`/`403`) the event
     * waits for its Store, and no other Store's intents are replayed.
     *
     * @param array<string, mixed> $event      Inbox row.
     * @param string               $payment_id Public Payment ID.
     * @return array<string, mixed> The association the replays bound.
     * @throws Error Retryably while an outcome stays unknown or intents are left, with the waiting
     *               `payment_connection_unavailable` while the event's Store is not connected, and
     *               permanently when none binds.
     */
    private function bind_by_replay(array $event, string $payment_id) : array
    {
        $connection = $this->connection_repository->get();
        if ('live' !== $connection['environment'] || '' === $connection['api_key'] || '' === $connection['store_ref']) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the argument is a stable code.
            throw new Error(self::CONNECTION_UNAVAILABLE, \true);
        }
        try {
            $payment = $this->client->get_payment((string) $connection['api_key'], $payment_id);
        } catch (Error $err) {
            if (404 === $err->http_status) {
                // The Payment belongs to another Store than the connected one.
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the argument is a stable code.
                throw new Error(self::CONNECTION_UNAVAILABLE, \true, 404);
            }
            $err = self::credential_error($err);
            throw $err;
        }
        $order_ref = $payment['order_ref'] ?? null;
        if (!\is_string($order_ref) || '' === $order_ref || ($event['order_ref'] ?? null) !== $order_ref) {
            throw new Error('payment_association_missing', \false);
        }
        $outcome = (new \TlyPay\GiveWp\Checkout\CreationService($this->payments, $this->connection_repository, $this->client))->bind_by_order_ref($order_ref, (string) $connection['store_ref'], $payment_id, self::REPLAY_BUDGET_SECS);
        $association = $this->payments->find_by_payment($payment_id);
        if (null !== $association) {
            return $association;
        }
        if ('unavailable' === $outcome) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the argument is a stable code.
            throw new Error(self::CONNECTION_UNAVAILABLE, \true);
        }
        if (\in_array($outcome, array('pending', 'unfinished'), \true)) {
            throw new Error('payment_association_pending', \true);
        }
        throw new Error('payment_association_missing', \false);
    }
    /**
     * Synchronizes one Payment without a signed Webhook event.
     *
     * @param string $payment_id Public Payment ID.
     * @throws Error On invalid authority, persistence, or GiveWP transition failure.
     */
    public function synchronize_payment(string $payment_id) : string
    {
        $association = $this->payments->find_by_payment($payment_id);
        if (null === $association) {
            throw new Error('payment_association_missing', \false);
        }
        $event = $this->snapshot_event($association, $payment_id);
        $payment = $this->read_authority($event, $association);
        $event['signed_status'] = $payment['status'];
        $event['signed_status_version'] = $payment['status_version'];
        return $this->apply_authority($event, $association, $payment);
    }
    /**
     * Resolves and synchronizes one GiveWP order association.
     *
     * @param int $order_id GiveWP order ID.
     * @throws Error On invalid authority, persistence, or GiveWP transition failure.
     */
    public function synchronize_order(int $order_id) : string
    {
        $association = $this->payments->find_by_order($order_id);
        if (null === $association || null === $association['payment_id']) {
            throw new Error('payment_association_missing', \false);
        }
        return $this->synchronize_payment((string) $association['payment_id']);
    }
    /**
     * Reads and validates the authoritative Payment.
     *
     * Only the Store that created the Payment may be asked for it. While that Store is not the
     * connected one (disconnected, or another Store connected since) the Payment waits for it with a
     * retryable outcome; the credentials of another Store are never used.
     *
     * @param array<string, mixed> $event       Signed or synthesized event facts.
     * @param array<string, mixed> $association Durable Payment association.
     * @return array<string, mixed>
     * @throws Error When connection or authority validation fails.
     */
    private function read_authority(array $event, array $association) : array
    {
        if ('live' !== (string) $association['environment'] || 'live' !== $event['environment']) {
            throw new Error('payment_connection_mismatch', \false);
        }
        $connection = self::connection_of($this->connection_repository, $association);
        try {
            $payment = $this->client->get_payment((string) $connection['api_key'], (string) $event['payment_id']);
        } catch (Error $err) {
            $err = self::credential_error($err);
            throw $err;
        }
        $this->validate_authority($event, $association, $payment);
        return $payment;
    }
    /**
     * Returns the connection of the Store an association belongs to.
     *
     * @param Repository           $connection_repository Stored connection.
     * @param array<string, mixed> $association           Durable Payment association.
     * @return array<string, mixed>
     * @throws Error With the retryable `payment_connection_unavailable` while that Store is not connected.
     */
    public static function connection_of(Repository $connection_repository, array $association) : array
    {
        $connection = $connection_repository->get();
        if ('live' !== $connection['environment'] || '' === $connection['api_key'] || '' === $connection['store_ref'] || $association['store_ref'] !== $connection['store_ref']) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the argument is a stable code.
            throw new Error(self::CONNECTION_UNAVAILABLE, \true);
        }
        return $connection;
    }
    /**
     * Treats a rejected Store credential (`401`, `403`: a revoked or replaced API Key) like a missing
     * connection, so the Payment waits for its Store to be connected again instead of failing.
     *
     * @param Error $err Public API failure.
     */
    public static function credential_error(Error $err) : Error
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message; the argument is a stable code.
        return \in_array($err->http_status, array(401, 403), \true) ? new Error(self::CONNECTION_UNAVAILABLE, \true, $err->http_status) : $err;
    }
    /**
     * Synthesizes invariant facts for recovery and manual reconciliation.
     *
     * @param array<string, mixed> $association Durable Payment association.
     * @param string               $payment_id Public Payment ID.
     * @return array<string, mixed>
     */
    private function snapshot_event(array $association, string $payment_id) : array
    {
        $request = \json_decode((string) $association['request_json'], \true);
        $source = \is_array($request) ? $request['source_amount'] ?? array() : array();
        return array('payment_id' => $payment_id, 'environment' => (string) $association['environment'], 'order_ref' => (string) $association['order_ref'], 'signed_status' => 'open', 'signed_status_version' => 0, 'source_kind' => (string) ($source['kind'] ?? ''), 'source_ref' => (string) ($source['currency'] ?? ''), 'source_amount_raw' => (string) ($source['amount_raw'] ?? ''), 'source_decimals' => (int) $association['source_decimals']);
    }
    /**
     * Claims and applies one validated authoritative version.
     *
     * @param array<string, mixed> $event       Signed or synthesized event facts.
     * @param array<string, mixed> $association Durable Payment association.
     * @param array<string, mixed> $payment    Authoritative Payment.
     * @throws Error On claim or persistence failure.
     * @throws \Throwable When a GiveWP hook fails.
     */
    private function apply_authority(array $event, array $association, array $payment) : string
    {
        $payment_id = (string) $event['payment_id'];
        $status = (string) $payment['status'];
        $version = (int) $payment['status_version'];
        $token = \bin2hex(\random_bytes(16));
        $claim = $this->payments->claim_authoritative_version($payment_id, $status, $version, $token, ($this->clock)(), self::CLAIM_LEASE_SECS);
        if ('claim_busy' === $claim) {
            throw new Error('payment_claim_busy', \true);
        }
        if ('claimed' !== $claim) {
            return $claim;
        }
        $order_id = (int) $association['order_id'];
        $projection = \in_array($status, array('expired', 'cancelled'), \true);
        try {
            if ($projection) {
                $this->payments->mark_cancel_projection($order_id);
            }
            $order = $this->load_order($order_id);
            if ($order->amount->getCurrency()->getCode() !== $payment['source_amount']['currency'] || \TlyPay\GiveWp\Checkout\Amount::to_raw($order->amount->formatToDecimal(), (int) $association['source_decimals']) !== $payment['source_amount']['amount_raw']) {
                throw new Error('payment_amount_mismatch', \false);
            }
            $this->transition($order, $status, $payment_id);
            return $this->payments->finalize_authoritative_version($payment_id, $status, $version, $token);
        } catch (\Throwable $err) {
            $this->payments->release_authoritative_claim($payment_id, $version, $token);
            throw $err;
        } finally {
            if ($projection) {
                $this->payments->clear_cancel_projection($order_id);
            }
        }
    }
    /**
     * Loads and validates the associated GiveWP order.
     *
     * @param int $order_id GiveWP order ID.
     * @return \Give\Donations\Models\Donation
     * @throws Error When the order no longer matches the Payment.
     */
    private function load_order(int $order_id) : \Give\Donations\Models\Donation
    {
        $order = ($this->order_loader)($order_id);
        if (!$order instanceof \Give\Donations\Models\Donation || 'tlypay_givewp' !== $order->gatewayId) {
            throw new Error('givewp_order_mismatch', \false);
        }
        return $order;
    }
    /**
     * Validates signed and authoritative merchant facts.
     *
     * @param array<string, mixed> $event       Claimed Inbox row.
     * @param array<string, mixed> $association Durable Payment association.
     * @param array<string, mixed> $payment    Authoritative Payment.
     * @throws Error When any identity, version, or amount differs.
     */
    private function validate_authority(array $event, array $association, array $payment) : void
    {
        if ($association['payment_id'] !== $payment['payment_id'] || (string) $association['order_ref'] !== $payment['order_ref']) {
            throw new Error('payment_authority_mismatch', \false);
        }
        $signed_version = (int) $event['signed_status_version'];
        if ($payment['status_version'] < $signed_version) {
            throw new Error('payment_authority_stale', \true);
        }
        if ($payment['status_version'] === $signed_version && $payment['status'] !== $event['signed_status']) {
            throw new Error('payment_event_conflict', \false);
        }
        $request = \json_decode((string) $association['request_json'], \true);
        $source = \is_array($request) ? $request['source_amount'] ?? null : null;
        $current = $payment['source_amount'];
        if ((string) $association['order_ref'] !== $event['order_ref'] || !\is_array($source) || 'fiat' !== ($source['kind'] ?? null) || 'fiat' !== $event['source_kind'] || $source['currency'] !== $event['source_ref'] || $source['amount_raw'] !== $event['source_amount_raw'] || (int) $association['source_decimals'] !== (int) $event['source_decimals'] || 'fiat' !== $current['kind'] || $source['currency'] !== $current['currency'] || $source['amount_raw'] !== $current['amount_raw'] || (int) $association['source_decimals'] !== $current['decimals']) {
            throw new Error('payment_amount_mismatch', \false);
        }
    }
    /**
     * Complete a sale through GiveWP so that its receipt and donor accounting hooks run once.
     *
     * @param \Give\Donations\Models\Donation $order      Local sale.
     * @param string                          $status     Verified Payment status.
     * @param string                          $payment_id Verified Payment ID.
     * @throws Error When GiveWP cannot persist the change.
     */
    private function transition(\Give\Donations\Models\Donation $order, string $status, string $payment_id) : void
    {
        $id = (int) $order->id;
        if (\in_array($order->status->getValue(), array('trash', 'refunded', 'revoked'), \true)) {
            return;
        }
        $next = match ($status) {
            'paid', 'overpaid' => 'publish',
            'expired' => 'abandoned',
            'cancelled' => 'failed' === $order->status->getValue() ? null : 'cancelled',
            'partially_paid' => 'abandoned' === $order->status->getValue() ? 'pending' : null,
            default => null,
        };
        if (null !== $next && 'publish' !== $order->status->getValue() && $next !== $order->status->getValue()) {
            if ('publish' === $next && give_get_payment_transaction_id($id) !== $payment_id) {
                // The sale completes only with its Payment reference stored; a failed write is retried.
                give_set_payment_transaction_id($id, $payment_id);
                if (give_get_payment_transaction_id($id) !== $payment_id) {
                    throw new Error('give_transaction_id_failed', \true);
                }
            }
            give_update_payment_status($id, $next);
            if ($next !== $this->load_order($id)->status->getValue()) {
                throw new Error('give_status_update_failed', \true);
            }
        }
        $note = match ($status) {
            'partially_paid' => __('A partial payment was received. The balance is still due.', 'tly-pay-for-givewp'),
            'overpaid' => __('The donor paid more than the donation amount. Review the payment in TLY Pay.', 'tly-pay-for-givewp'),
            'review_required' => __('Review this payment in TLY Pay.', 'tly-pay-for-givewp'),
            default => '',
        };
        if ('' !== $note && !\in_array($note, ($this->note_reader)($id), \true) && !give_insert_payment_note($id, $note)) {
            throw new Error('give_order_note_failed', \true);
        }
    }
}

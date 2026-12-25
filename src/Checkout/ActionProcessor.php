<?php

/**
 * Durable cancellation, recovery, and administrator retry actions.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Config\Release;
use TlyPay\GiveWp\Config\Repository;
/**
 * Coordinates bounded single-order background work.
 *
 * The recovery action also replays the creation of a `creating` intent until it is bound or failed.
 */
final class ActionProcessor
{
    public const CANCEL_HOOK = 'tlypay_givewp_cancel_payment';
    public const RECOVERY_HOOK = 'tlypay_givewp_recover_payment';
    public const RECONCILE_HOOK = 'tlypay_givewp_reconcile_payment';
    public const REPAIR_HOOK = 'tlypay_givewp_repair_payment_actions';
    private const DELAYS = array(60, 300, 900, 3600, 21600, 86400);
    private const TERMINAL = array('paid', 'overpaid', 'expired', 'cancelled', 'review_required');
    /** Interval between checks while an action waits for its Store to be connected again. */
    private const CONNECTION_WAIT_SECS = 3600;
    /** Age of an intent after which an action stops waiting for its Store. */
    private const CONNECTION_WAIT_LIMIT_SECS = 7776000;
    /** One cancellation attempt now and one more after each retry delay. */
    public static function cancel_attempt_limit() : int
    {
        return 1 + \count(self::DELAYS);
    }
    /**
     * WordPress cron writer.
     *
     * @var callable(string, int, int): int
     */
    private $scheduler;
    /**
     * Pending action reader.
     *
     * @var callable(string, int): bool
     */
    private $action_exists;
    /**
     * Binds optional test doubles or runtime services.
     *
     * @param PaymentSynchronizer|null             $synchronizer Authoritative synchronizer.
     * @param PaymentRepository|null               $payments    Durable Payment repository.
     * @param Repository|null                      $connection_repository     Active connection repository.
     * @param Client|null                          $client       Public API client.
     * @param callable(string, int, int): int|null $scheduler Action scheduler.
     * @param callable(string, int): bool|null     $action_exists Pending action reader.
     */
    public function __construct(private readonly ?\TlyPay\GiveWp\Checkout\PaymentSynchronizer $synchronizer = null, private readonly ?\TlyPay\GiveWp\Checkout\PaymentRepository $payments = null, private readonly ?Repository $connection_repository = null, private readonly ?Client $client = null, ?callable $scheduler = null, ?callable $action_exists = null)
    {
        $this->scheduler = $scheduler ?? static fn(string $hook, int $order_id, int $run_at): int => (int) wp_schedule_single_event($run_at, $hook, array($order_id));
        $this->action_exists = $action_exists ?? static fn(string $hook, int $order_id): bool => \false !== wp_next_scheduled($hook, array($order_id));
    }
    /**
     * Registers GiveWP and WordPress cron callbacks.
     *
     * Actions are scheduled when a Payment is created, a creation response is lost, or a sale is
     * cancelled; one hourly WP-Cron repair schedules what a crash or a lost action left behind,
     * instead of a scan on every request.
     */
    public function register() : void
    {
        add_filter('give_mark_abandoned_donation_gateways', static fn(array $gateways): array => \array_merge($gateways, array(\TlyPay\GiveWp\Checkout\Gateway::ID)));
        add_action('give_update_payment_status', array($this, 'order_status_changed'), 10, 3);
        add_action('trashed_post', array($this, 'post_removed'));
        add_action('before_delete_post', array($this, 'post_removed'));
        add_action('givewp_donation_deleting', fn(\Give\Donations\Models\Donation $donation) => $this->request_cancel($donation->id));
        add_action(self::CANCEL_HOOK, array($this, 'cancel'));
        add_action(self::RECOVERY_HOOK, array($this, 'recover'));
        add_action(self::RECONCILE_HOOK, array($this, 'reconcile'));
        add_action(self::REPAIR_HOOK, array($this, 'repair_required'));
        add_action('init', array($this, 'ensure_repair_scheduled'));
    }
    /**
     * Ensures the hourly repair event exists.
     *
     * Runs on `init`: reading the cron schedules applies the `cron_schedules` filter, whose
     * translated labels must not load before `init`.
     */
    public function ensure_repair_scheduled() : void
    {
        if (\false === wp_next_scheduled(self::REPAIR_HOOK)) {
            wp_schedule_event(\time(), 'hourly', self::REPAIR_HOOK);
        }
    }
    /**
     * Queue cancellation for trashed or deleted donation posts.
     *
     * @param int $id WordPress post ID.
     */
    public function post_removed(int $id) : void
    {
        if ('give_payment' === get_post_type($id)) {
            $this->request_cancel($id);
        }
    }
    /**
     * Respond to a GiveWP cancellation, abandonment or move to Trash.
     *
     * @param int    $order_id Donation ID.
     * @param string $to New status.
     * @param string $from Previous status.
     */
    public function order_status_changed(int $order_id, string $to, string $from) : void
    {
        if (\in_array($to, array('abandoned', 'cancelled', 'failed', 'trash'), \true) && $from !== $to) {
            $this->request_cancel($order_id);
        }
    }
    /**
     * The payment association survives deletion of the GiveWP sale.
     *
     * Runs inside GiveWP's status change and deletion hooks, so a failure never reaches GiveWP: it is
     * logged, and a cancellation that could be marked as required is scheduled by the repair.
     *
     * @param int $order_id Order ID.
     */
    public function request_cancel(int $order_id) : void
    {
        try {
            $row = $this->repository()->find_by_order($order_id);
            if ($row && (null !== $row['payment_id'] || \TlyPay\GiveWp\Checkout\CreationService::creating($row)) && !\in_array($row['status'], self::TERMINAL, \true) && !$this->repository()->consume_cancel_projection($order_id)) {
                $this->request_action($order_id, 'cancel', self::CANCEL_HOOK, 0);
            }
        } catch (\Throwable $err) {
            $code = $err instanceof Error ? $err->public_code : 'payment_action_failed';
            try {
                // The cancel action reads the Payment before cancelling it, so a redundant request is harmless.
                $this->repository()->require_action($order_id, 'cancel');
                \Give\Log\Log::warning(\sprintf('Cancelling the TLY Pay payment of order %d could not be scheduled (%s); it is retried in the background.', $order_id, $code));
            } catch (\Throwable) {
                \Give\Log\Log::warning(\sprintf('Cancelling the TLY Pay payment of order %d could not be recorded (%s).', $order_id, $code));
            }
        }
    }
    /**
     * Requests one administrator reconciliation of an associated order.
     *
     * @param int $order_id GiveWP order ID.
     * @throws Error When scheduling cannot be verified.
     * @throws \Throwable When durable schedule state cannot be updated.
     */
    public function schedule_reconcile(int $order_id) : void
    {
        $this->request_action($order_id, 'reconcile', self::RECONCILE_HOOK, 0);
    }
    /**
     * Processes one cancellation attempt.
     *
     * @param int $order_id GiveWP order ID.
     */
    public function cancel(int $order_id) : void
    {
        $this->run_action($order_id, 'cancel', self::CANCEL_HOOK, function (array $association) : void {
            $connection = $this->connection($association);
            try {
                $payment = $this->client()->get_payment((string) $connection['api_key'], (string) $association['payment_id']);
                if ($association['order_ref'] !== $payment['order_ref']) {
                    throw new Error('payment_identity_mismatch', \false);
                }
                if ('open' === $payment['status']) {
                    $payment = $this->client()->cancel_payment((string) $connection['api_key'], (string) $association['payment_id']);
                    if ('open' === $payment['status']) {
                        throw new Error('payment_still_open', \true);
                    }
                }
            } catch (Error $err) {
                // A conflict may race settlement. The next attempt rereads the actual status.
                if (409 === $err->http_status) {
                    throw new Error('payment_cancel_conflict', \true);
                }
                if (404 === $err->http_status && 'not_found' === $err->public_code) {
                    return;
                }
                $err = \TlyPay\GiveWp\Checkout\PaymentSynchronizer::credential_error($err);
                throw $err;
            }
            //end try
            if (\Give\Donations\Models\Donation::find((int) $association['order_id'])) {
                $this->synchronizer()->synchronize_order((int) $association['order_id']);
            }
        }, \false);
    }
    /**
     * Processes one bounded nonterminal recovery attempt.
     *
     * @param int $order_id GiveWP order ID.
     */
    public function recover(int $order_id) : void
    {
        $this->run_action($order_id, 'recovery', self::RECOVERY_HOOK, fn(): string => $this->synchronizer()->synchronize_order($order_id), \true);
    }
    /**
     * Processes one administrator reconciliation attempt.
     *
     * @param int $order_id GiveWP order ID.
     */
    public function reconcile(int $order_id) : void
    {
        $this->run_action($order_id, 'reconcile', self::RECONCILE_HOOK, fn(): string => $this->synchronizer()->synchronize_order($order_id), \false);
    }
    /**
     * Schedules the first recovery for one associated order.
     *
     * @param int $order_id GiveWP order ID.
     * @throws Error When the durable intent or scheduler cannot be persisted.
     */
    public function schedule_recovery(int $order_id) : void
    {
        $this->request_action($order_id, 'recovery', self::RECOVERY_HOOK, self::DELAYS[0]);
    }
    /**
     * Schedules the replay of a `creating` intent whose creation response was lost, once the
     * packaged recovery delay and any `Retry-After` the API announced have passed.
     *
     * @param int      $order_id         GiveWP order ID.
     * @param int|null $retry_after_secs Server-requested wait, when the failure announced one.
     * @throws Error When the durable intent or scheduler cannot be persisted.
     */
    public function schedule_creation_replay(int $order_id, ?int $retry_after_secs = null) : void
    {
        $delay = Release::payment_recovery_delay_secs();
        if ($delay > 0) {
            // A server-announced wait (`429`/`503` with `Retry-After`) is never cut short.
            $this->request_action($order_id, 'recovery', self::RECOVERY_HOOK, \max($delay, $retry_after_secs ?? 0));
        }
    }
    /** Repairs at most 100 durable association-to-scheduler crash gaps and schedules due creation replays. */
    public function repair_required() : void
    {
        try {
            $this->repository()->install();
            // Without a packaged recovery delay no `creating` intent is due, so none is replayed while in flight.
            $delay = Release::payment_recovery_delay_secs();
            $created_before = $delay > 0 ? \time() - $delay : 0;
            foreach ($this->repository()->recovery_repairs($created_before) as $association) {
                try {
                    $order_id = (int) $association['order_id'];
                    if (null === $association['payment_id'] && null !== $association['creation_err']) {
                        $this->creation()->end_rejected_donation($order_id);
                        continue;
                    }
                    if (null === $association['payment_id'] && (int) $association['cancel_required']) {
                        $this->ensure_scheduled($order_id, 'cancel', self::CANCEL_HOOK, 0);
                        continue;
                    }
                    if (null === $association['payment_id']) {
                        $this->request_action($order_id, 'recovery', self::RECOVERY_HOOK, 0);
                        continue;
                    }
                    if (1 === (int) $association['recovery_required']) {
                        $this->ensure_scheduled($order_id, 'recovery', self::RECOVERY_HOOK, self::DELAYS[\min((int) $association['recovery_attempt'], \count(self::DELAYS) - 1)]);
                    }
                    if (1 === (int) $association['cancel_required'] && (int) $association['cancel_attempt'] < self::cancel_attempt_limit()) {
                        $this->ensure_scheduled($order_id, 'cancel', self::CANCEL_HOOK, self::DELAYS[\min((int) $association['cancel_attempt'], \count(self::DELAYS) - 1)]);
                    }
                    if (1 === (int) $association['reconcile_required']) {
                        $this->ensure_scheduled($order_id, 'reconcile', self::RECONCILE_HOOK, self::DELAYS[\min((int) $association['reconcile_attempt'], \count(self::DELAYS) - 1)]);
                    }
                } catch (\Throwable) {
                    continue;
                }
                //end try
            }
            //end foreach
        } catch (\Throwable) {
            return;
        }
        //end try
    }
    /**
     * Runs one durable action with bounded sanitized failure handling.
     *
     * @param int      $order_id            GiveWP order ID.
     * @param string   $kind                Durable action kind.
     * @param string   $hook                WordPress cron hook.
     * @param callable $operation           Action operation.
     * @param bool     $continue_nonterminal Whether nonterminal success schedules recovery.
     */
    private function run_action(int $order_id, string $kind, string $hook, callable $operation, bool $continue_nonterminal) : void
    {
        try {
            // A queued action may run before any checkout or Webhook installed the current schema.
            $this->repository()->install();
            $attempt = $this->repository()->begin_action($order_id, $kind);
        } catch (\Throwable) {
            return;
        }
        if (null === $attempt) {
            return;
        }
        try {
            $association = $this->repository()->find_by_order($order_id);
            if (null !== $association && \in_array($kind, array('cancel', 'recovery'), \true) && \TlyPay\GiveWp\Checkout\CreationService::creating($association)) {
                if ('cancel' === $kind) {
                    // Only an in-flight create can supply a binding. Replaying here could open a new Payment.
                    $this->safe_schedule_next($order_id, $kind, $hook, $attempt);
                    return;
                }
                $retry_after = null;
                $outcome = $this->creation()->replay($association, null, $retry_after);
                if ('unavailable' === $outcome) {
                    $this->wait_for_connection($order_id, $kind, $hook);
                    return;
                }
                if ('pending' === $outcome) {
                    $this->safe_schedule_next($order_id, $kind, $hook, $attempt, $retry_after);
                    return;
                }
                $association = $this->repository()->find_by_order($order_id);
            }
            if (null === $association || null === $association['payment_id']) {
                $this->repository()->complete_action($order_id, $kind);
                return;
            }
            $operation($association);
            $latest = $this->repository()->find_by_order($order_id);
            if (!$continue_nonterminal || null === $latest || \in_array((string) $latest['status'], self::TERMINAL, \true)) {
                $this->repository()->complete_action($order_id, $kind);
                return;
            }
            $this->safe_schedule_next($order_id, $kind, $hook, $attempt);
        } catch (\Throwable $err) {
            $classified = $err instanceof Error ? $err : new Error('payment_action_failed', \true);
            if (\TlyPay\GiveWp\Checkout\PaymentSynchronizer::CONNECTION_UNAVAILABLE === $classified->public_code) {
                $this->wait_for_connection($order_id, $kind, $hook);
                return;
            }
            if (!$classified->retryable && 'cancel' !== $kind) {
                try {
                    $this->repository()->complete_action($order_id, $kind);
                } catch (\Throwable) {
                    return;
                }
                return;
            }
            $this->safe_schedule_next($order_id, $kind, $hook, $attempt, $classified->retry_after_secs, $association['payment_id'] ?? null);
        }
        //end try
    }
    /**
     * Keeps an action whose Store is not connected for when that Store connects again.
     *
     * The action stays required and its attempt is not consumed: it runs again hourly, and stops
     * waiting only once its intent is as old as the 90-day notification retention.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     * @param string $hook     WordPress cron hook.
     */
    private function wait_for_connection(int $order_id, string $kind, string $hook) : void
    {
        try {
            $row = $this->repository()->find_by_order($order_id);
            $created = \is_string($row['created_at'] ?? null) ? \strtotime($row['created_at'] . ' UTC') : \false;
            if ('cancel' !== $kind && \false !== $created && \time() - $created >= self::CONNECTION_WAIT_LIMIT_SECS) {
                $this->repository()->complete_action($order_id, $kind);
                return;
            }
            $this->ensure_scheduled($order_id, $kind, $hook, self::CONNECTION_WAIT_SECS);
        } catch (\Throwable) {
            return;
        }
    }
    /**
     * Suppresses scheduler failures after durable retry state is retained.
     *
     * @param int         $order_id         GiveWP order ID.
     * @param string      $kind             Durable action kind.
     * @param string      $hook             WordPress cron hook.
     * @param int         $attempt          Durable attempt.
     * @param int|null    $retry_after_secs Server-requested wait, when the failure announced one.
     * @param string|null $payment_id Binding observed by this attempt.
     */
    private function safe_schedule_next(int $order_id, string $kind, string $hook, int $attempt, ?int $retry_after_secs = null, ?string $payment_id = null) : void
    {
        try {
            $this->schedule_next($order_id, $kind, $hook, $attempt, $retry_after_secs, $payment_id);
        } catch (\Throwable) {
            return;
        }
    }
    /**
     * Advances and schedules the next bounded attempt, waiting at least any server `Retry-After`.
     *
     * @param int         $order_id         GiveWP order ID.
     * @param string      $kind             Durable action kind.
     * @param string      $hook             WordPress cron hook.
     * @param int         $attempt          Durable attempt.
     * @param int|null    $retry_after_secs Server-requested wait, when the failure announced one.
     * @param string|null $payment_id Binding observed by this attempt.
     */
    private function schedule_next(int $order_id, string $kind, string $hook, int $attempt, ?int $retry_after_secs, ?string $payment_id) : void
    {
        $delay_index = 'recovery' === $kind ? $attempt + 1 : $attempt;
        if ($delay_index >= \count(self::DELAYS)) {
            if ('cancel' === $kind) {
                $this->report_cancel_failure($order_id, $payment_id);
            } else {
                $this->repository()->complete_action($order_id, $kind);
            }
            return;
        }
        $delay = \min(\max(self::DELAYS[$delay_index], $retry_after_secs ?? 0), self::DELAYS[\count(self::DELAYS) - 1]);
        if ($this->repository()->advance_action($order_id, $kind, $attempt)) {
            $this->ensure_scheduled($order_id, $kind, $hook, $delay);
        }
    }
    /**
     * Retain unresolved cancellation for review after bounded attempts.
     *
     * @param int         $order_id Donation ID.
     * @param string|null $payment_id Last known binding.
     * @throws Error When the note or retained cancellation cannot be saved.
     */
    private function report_cancel_failure(int $order_id, ?string $payment_id) : void
    {
        $note = __('TLY Pay could not confirm cancellation. Check the payment in your TLY Pay store.', 'tly-pay-for-givewp');
        if (\Give\Donations\Models\Donation::find($order_id)) {
            if (!\in_array($note, \array_column(give_get_payment_notes($order_id), 'comment_content'), \true) && !give_insert_payment_note($order_id, $note)) {
                throw new Error('give_order_note_failed', \true);
            }
        } else {
            \Give\Log\Log::warning(\sprintf('Donation %d: %s', $order_id, $note));
        }
        $this->repository()->suspend_cancel($order_id, $payment_id);
    }
    /**
     * Marks a new durable action intent and verifies scheduling.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     * @param string $hook     WordPress cron hook.
     * @param int    $delay    Delay in seconds.
     */
    private function request_action(int $order_id, string $kind, string $hook, int $delay) : void
    {
        $this->repository()->require_action($order_id, $kind);
        $this->ensure_scheduled($order_id, $kind, $hook, $delay);
    }
    /**
     * Creates or verifies one pending order-ID-only action.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     * @param string $hook     WordPress cron hook.
     * @param int    $delay       Delay in seconds.
     * @throws Error When scheduling cannot be verified.
     * @throws \Throwable When durable schedule state cannot be updated.
     */
    private function ensure_scheduled(int $order_id, string $kind, string $hook, int $delay) : void
    {
        $run_at = \time() + $delay;
        $exists = ($this->action_exists)($hook, $order_id);
        if ($exists) {
            $this->repository()->claim_action_schedule($order_id, $kind, $run_at);
            return;
        }
        if (!$this->repository()->claim_action_schedule($order_id, $kind, $run_at)) {
            $exists = ($this->action_exists)($hook, $order_id);
            if ($exists) {
                return;
            }
            throw new Error('payment_scheduler_busy', \true);
        }
        try {
            $action_id = ($this->scheduler)($hook, $order_id, $run_at);
            if (0 === $action_id && !($this->action_exists)($hook, $order_id)) {
                throw new Error('payment_scheduler_unavailable', \true);
            }
        } catch (\Throwable $err) {
            $this->repository()->release_action_schedule($order_id, $kind);
            throw $err instanceof Error ? $err : new Error('payment_scheduler_unavailable', \true);
        }
    }
    /** Returns the durable Payment repository. */
    private function repository() : \TlyPay\GiveWp\Checkout\PaymentRepository
    {
        global $wpdb;
        return $this->payments ?? new \TlyPay\GiveWp\Checkout\PaymentRepository($wpdb);
    }
    /** Returns the shared authoritative synchronizer. */
    private function synchronizer() : \TlyPay\GiveWp\Checkout\PaymentSynchronizer
    {
        return $this->synchronizer ?? new \TlyPay\GiveWp\Checkout\PaymentSynchronizer($this->repository(), $this->connection_repository ?? new Repository(), $this->client());
    }
    /** Returns the creation service that replays `creating` intents. */
    private function creation() : \TlyPay\GiveWp\Checkout\CreationService
    {
        return new \TlyPay\GiveWp\Checkout\CreationService($this->repository(), $this->connection_repository ?? new Repository(), $this->client(), $this);
    }
    /** Returns the Public API client. */
    private function client() : Client
    {
        return $this->client ?? new Client();
    }
    /**
     * Reads the active connection bound to an association.
     *
     * @param array<string, mixed> $association Durable Payment association.
     * @return array<string, mixed>
     * @throws Error When the association is not live, or retryably while its Store is not connected.
     */
    private function connection(array $association) : array
    {
        if ('live' !== ($association['environment'] ?? null)) {
            throw new Error('payment_connection_mismatch', \false);
        }
        return \TlyPay\GiveWp\Checkout\PaymentSynchronizer::connection_of($this->connection_repository ?? new Repository(), $association);
    }
}

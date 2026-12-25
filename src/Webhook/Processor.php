<?php

/**
 * WordPress cron Webhook worker.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Webhook;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Checkout\PaymentRepository;
use TlyPay\GiveWp\Checkout\PaymentSynchronizer;
use TlyPay\GiveWp\Config\Repository;
/**
 * Runs authoritative synchronization with bounded retries and retention; a retry waits at least
 * any `Retry-After` the API announced.
 *
 * An hourly sweep schedules every unfinished event whose run is due again, so an event whose action
 * was lost (plugin deactivation, a failed scheduler write after `retrying`) still runs. An event of a
 * Payment whose Store is not connected waits for that Store without consuming its retries.
 */
final class Processor
{
    public const PRUNE_HOOK = 'tlypay_givewp_prune_webhook_events';
    public const RECOVERY_HOOK = 'tlypay_givewp_recover_webhook_event';
    public const SWEEP_HOOK = 'tlypay_givewp_sweep_webhook_events';
    private const RETRY_DELAYS = array(60, 300, 900, 3600, 21600, 86400);
    private const LEASE_SECS = 300;
    private const RETENTION_SECS = 7776000;
    private const PRUNE_INTERVAL_SECS = 86400;
    private const CONNECTION_WAIT_SECS = 3600;
    /**
     * Retry action scheduler.
     *
     * @var callable(string, int, int): bool
     */
    private $scheduler;
    /**
     * Current Unix time provider.
     *
     * @var callable(): int
     */
    private $clock;
    /**
     * Durable Event Inbox.
     *
     * @var EventInbox
     */
    private \TlyPay\GiveWp\Webhook\EventInbox $inbox;
    /**
     * Authoritative synchronization function.
     *
     * @var callable(array<string, mixed>): string
     */
    private $synchronize;
    /**
     * Binds Inbox, synchronization, scheduling, and time dependencies.
     *
     * @param EventInbox|null                                                 $inbox        Durable Event Inbox.
     * @param PaymentSynchronizer|callable(array<string, mixed>): string|null $synchronizer Synchronization service.
     * @param callable(string, int, int): bool|null                           $scheduler    Retry scheduler.
     * @param callable(): int|null                                            $clock        Current Unix time provider.
     */
    public function __construct(?\TlyPay\GiveWp\Webhook\EventInbox $inbox = null, PaymentSynchronizer|callable|null $synchronizer = null, ?callable $scheduler = null, ?callable $clock = null)
    {
        global $wpdb;
        $this->inbox = $inbox ?? new \TlyPay\GiveWp\Webhook\EventInbox($wpdb);
        $service = $synchronizer ?? new PaymentSynchronizer(new PaymentRepository($wpdb), new Repository(), new Client());
        $this->synchronize = \is_callable($service) ? $service : array($service, 'synchronize');
        $this->scheduler = $scheduler ?? static function (string $event_id, int $attempt, int $run_at) : bool {
            $args = array($event_id, $attempt);
            return self::schedule(\TlyPay\GiveWp\Webhook\Controller::ACTION_HOOK, $args, $run_at);
        };
        $this->clock = $clock ?? static fn(): int => \time();
    }
    /** Registers worker, retention, one unique daily prune action and one unique hourly sweep. */
    public function register() : void
    {
        add_action(\TlyPay\GiveWp\Webhook\Controller::ACTION_HOOK, array($this, 'process'), 10, 2);
        add_action(self::RECOVERY_HOOK, array($this, 'process'), 10, 3);
        add_action(self::PRUNE_HOOK, array($this, 'prune'));
        add_action(self::SWEEP_HOOK, array($this, 'sweep'));
        $this->ensure_prune_scheduled();
        if (\false === wp_next_scheduled(self::SWEEP_HOOK)) {
            // The first sweep runs right away, so a reactivated plugin resumes its unfinished events.
            wp_schedule_event(\time(), 'hourly', self::SWEEP_HOOK);
        }
    }
    /**
     * Processes one exact Inbox attempt under a durable lease.
     *
     * @param string $event_id Typed Event ID.
     * @param int    $attempt      Zero-based attempt.
     * @param string $recovery_ref Prior recovery claim token, when applicable.
     * @throws Error When guarded outcome persistence fails.
     */
    public function process(string $event_id, int $attempt = 0, string $recovery_ref = '') : void
    {
        $now = ($this->clock)();
        $token = \substr(\hash('sha256', $recovery_ref . \random_bytes(16)), 0, 32);
        $event = null;
        try {
            $this->inbox->install();
            $event = $this->inbox->claim($event_id, $attempt, $token, $now, self::LEASE_SECS);
            if (null === $event) {
                return;
            }
            if (!$this->ensure_recovery_scheduled($event_id, $attempt, $token, $now + self::LEASE_SECS + 1)) {
                throw new Error('webhook_scheduler_unavailable', \true);
            }
            $outcome = ($this->synchronize)($event);
            $this->inbox->succeed($event_id, $attempt, $token, $outcome, ($this->clock)());
        } catch (Error $err) {
            if (null === $event) {
                return;
            }
            if (PaymentSynchronizer::CONNECTION_UNAVAILABLE === $err->public_code) {
                $this->wait_for_connection($event, $event_id, $attempt, $token);
                return;
            }
            if (!$err->retryable || $attempt >= \count(self::RETRY_DELAYS)) {
                $this->inbox->fail($event_id, $attempt, $token, $err->public_code, ($this->clock)());
                return;
            }
            $next_attempt = $attempt + 1;
            $delay = \min(\max(self::RETRY_DELAYS[$attempt], $err->retry_after_secs ?? 0), self::RETRY_DELAYS[\count(self::RETRY_DELAYS) - 1]);
            $run_at = ($this->clock)() + $delay;
            $this->inbox->retry($event_id, $attempt, $token, $err->public_code, $run_at, ($this->clock)());
            try {
                ($this->scheduler)($event_id, $next_attempt, $run_at);
            } catch (\Throwable) {
                return;
            }
        } catch (\Throwable) {
            $this->inbox->fail($event_id, $attempt, $token, 'webhook_processing_failed', ($this->clock)());
        }
        //end try
    }
    /** Schedules one bounded batch of unfinished events that are due and may have lost their action. */
    public function sweep() : void
    {
        try {
            $this->inbox->install();
            $now = ($this->clock)();
            foreach ($this->inbox->due($now) as $row) {
                $event_id = (string) $row['event_id'];
                $attempt = (int) $row['attempt_count'];
                $next_at = \is_string($row['next_attempt_at'] ?? null) ? \strtotime($row['next_attempt_at'] . ' UTC') : \false;
                try {
                    if (($this->scheduler)($event_id, $attempt, \false !== $next_at && $next_at > $now ? $next_at : $now)) {
                        $this->inbox->mark_scheduled($event_id, $attempt, $now);
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        } catch (\Throwable) {
            return;
        }
    }
    /** Deletes one bounded batch of terminal Inbox rows older than 90 days. */
    public function prune() : void
    {
        try {
            $this->inbox->install();
            $this->inbox->prune_terminal_before(($this->clock)() - self::RETENTION_SECS);
        } catch (Error) {
            return;
        }
    }
    /**
     * Keeps an event whose Store is not connected for when that Store connects again.
     *
     * The attempt is not consumed: the event is checked again hourly, by its own action or by the
     * sweep, and fails only once it is as old as the Inbox retention.
     *
     * @param array<string, mixed> $event    Claimed Inbox row.
     * @param string               $event_id Typed Event ID.
     * @param int                  $attempt  Current attempt.
     * @param string               $token    Lease token.
     * @throws Error When guarded outcome persistence fails.
     */
    private function wait_for_connection(array $event, string $event_id, int $attempt, string $token) : void
    {
        $now = ($this->clock)();
        $received_at = \is_string($event['received_at'] ?? null) ? \strtotime($event['received_at'] . ' UTC') : \false;
        if (\false !== $received_at && $now - $received_at >= self::RETENTION_SECS) {
            $this->inbox->fail($event_id, $attempt, $token, PaymentSynchronizer::CONNECTION_UNAVAILABLE, $now);
            return;
        }
        $run_at = $now + self::CONNECTION_WAIT_SECS;
        $this->inbox->defer($event_id, $attempt, $token, PaymentSynchronizer::CONNECTION_UNAVAILABLE, $run_at, $now);
        try {
            ($this->scheduler)($event_id, $attempt, $run_at);
        } catch (\Throwable) {
            return;
        }
    }
    /**
     * Checks one exact pending or running action.
     *
     * @param string            $hook Action hook.
     * @param array<int, mixed> $args Exact arguments.
     * @param int               $run_at Earliest execution time.
     */
    private static function schedule(string $hook, array $args, int $run_at) : bool
    {
        return \false !== wp_next_scheduled($hook, $args) || \true === wp_schedule_single_event($run_at, $hook, $args) || \false !== wp_next_scheduled($hook, $args);
    }
    /**
     * Ensures one lease-expiry recovery action exists for the claimed attempt.
     *
     * @param string $event_id Typed Event ID.
     * @param int    $attempt  Exact attempt.
     * @param string $token    Claim token used for unique recovery identity.
     * @param int    $run_at   Lease-expiry Unix time.
     */
    private function ensure_recovery_scheduled(string $event_id, int $attempt, string $token, int $run_at) : bool
    {
        $args = array($event_id, $attempt, $token);
        return self::schedule(self::RECOVERY_HOOK, $args, $run_at);
    }
    /** Ensures one unique daily retention action exists. */
    private function ensure_prune_scheduled() : void
    {
        if (\false === wp_next_scheduled(self::PRUNE_HOOK)) {
            wp_schedule_event(\time() + self::PRUNE_INTERVAL_SECS, 'daily', self::PRUNE_HOOK);
        }
    }
}

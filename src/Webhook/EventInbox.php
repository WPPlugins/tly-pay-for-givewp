<?php

/**
 * Durable Webhook Event Inbox.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Webhook;

use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Config\Connection;
/**
 * Persists signed event identity and safe processing state without raw bodies.
 */
class EventInbox
{
    public const SCHEMA_OPTION = 'tlypay_givewp_webhook_schema_version';
    public const SCHEMA_VERSION = '1';
    /**
     * Creates the repository for one WordPress database.
     *
     * @param \wpdb $db WordPress database connection.
     */
    public function __construct(protected readonly \wpdb $db)
    {
    }
    /**
     * Installs the Event Inbox table.
     *
     * @throws Error When the schema cannot be persisted.
     */
    public function install() : void
    {
        if (self::SCHEMA_VERSION === get_option(self::SCHEMA_OPTION)) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $this->table();
        $collation = $this->db->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (\n id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n event_id char(22) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n body_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n payment_id varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n environment varchar(16) NOT NULL,\n order_ref varchar(191) DEFAULT NULL,\n signed_status varchar(32) NOT NULL,\n signed_status_version bigint(20) unsigned NOT NULL,\n source_kind varchar(16) NOT NULL,\n source_ref varchar(191) NOT NULL,\n source_amount_raw varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n source_decimals int unsigned NOT NULL,\n occurred_at datetime NOT NULL,\n processing_state varchar(16) NOT NULL,\n attempt_count int unsigned NOT NULL DEFAULT 0,\n lease_token char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,\n lease_until datetime DEFAULT NULL,\n outcome varchar(64) DEFAULT NULL,\n next_attempt_at datetime DEFAULT NULL,\n received_at datetime NOT NULL,\n updated_at datetime NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY event_id (event_id),\n KEY payment_version (payment_id,signed_status_version)\n) {$collation};");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify durable global Event ID uniqueness before accepting Webhooks.
        $indexes = $this->db->get_results($this->db->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
        $valid = \false;
        foreach ($indexes ?? array() as $index) {
            if ('event_id' === $index['Key_name'] && 0 === (int) $index['Non_unique'] && 'event_id' === $index['Column_name']) {
                $valid = \true;
            }
        }
        if (!$valid) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, \false);
    }
    /**
     * Inserts an event or identifies an identical replay or ID conflict.
     *
     * @param array<string, mixed> $event     Parsed exact envelope.
     * @param string               $body_hash Exact body SHA-256 digest.
     * @return array{result: string, event: array<string, mixed>}
     * @throws Error On storage failure.
     */
    public function receive(array $event, string $body_hash) : array
    {
        $data = $event['data'];
        $source_amount = $data['source_amount'];
        $source_ref = 'fiat' === $source_amount['kind'] ? $source_amount['currency'] : $source_amount['pricing_ref'];
        $now = \gmdate('Y-m-d H:i:s');
        $occurred_at = \gmdate('Y-m-d H:i:s', (int) \strtotime($event['occurred_at']));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic unique Event Inbox insertion is the deduplication boundary.
        $saved = $this->db->query($this->db->prepare('INSERT IGNORE INTO %i (event_id, body_hash, payment_id, environment, order_ref, signed_status, signed_status_version, source_kind, source_ref, source_amount_raw, source_decimals, occurred_at, processing_state, received_at, updated_at) VALUES (%s, %s, %s, %s, %s, %s, %d, %s, %s, %s, %d, %s, %s, %s, %s)', $this->table(), $event['event_id'], $body_hash, $data['payment_id'], Connection::ENVIRONMENT, $data['order_ref'], $data['status'], $data['status_version'], $source_amount['kind'], $source_ref, $source_amount['amount_raw'], $source_amount['decimals'], $occurred_at, 'received', $now, $now));
        if (\false === $saved) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        $row = $this->find($event['event_id']);
        if (null === $row) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        if (1 === $saved) {
            return array('result' => 'inserted', 'event' => $row);
        }
        return array('result' => \hash_equals((string) $row['body_hash'], $body_hash) ? 'duplicate' : 'conflict', 'event' => $row);
    }
    /**
     * Reads one Event Inbox row.
     *
     * @param string $event_id Typed Event ID.
     * @return array<string, mixed>|null
     * @throws Error When storage is unavailable.
     */
    public function find(string $event_id) : ?array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable processing state must bypass object caches.
        $row = $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE event_id = %s', $this->table(), $event_id), ARRAY_A);
        if ('' !== $this->db->last_error) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        return $row;
    }
    /**
     * Reads the signed status notifications received for one Payment, oldest version first.
     *
     * @param string $payment_id Public Payment ID.
     * @return array<int, array<string, mixed>>
     * @throws Error When storage is unavailable.
     */
    public function history(string $payment_id) : array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded diagnostic read of the plugin-owned Inbox.
        $rows = $this->db->get_results($this->db->prepare('SELECT signed_status, signed_status_version, occurred_at, received_at, processing_state, outcome FROM %i WHERE payment_id = %s ORDER BY signed_status_version ASC, id ASC LIMIT 100', $this->table(), $payment_id), ARRAY_A);
        if ('' !== $this->db->last_error) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        return \is_array($rows) ? $rows : array();
    }
    /**
     * Records that the exact attempt has a pending Action Scheduler action.
     *
     * @param string $event_id Typed Event ID.
     * @param int    $attempt  Exact scheduled attempt.
     * @param int    $now      Current Unix time.
     * @throws Error On storage failure.
     */
    public function mark_scheduled(string $event_id, int $attempt, int $now) : void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Expected state and attempt prevent terminal regression.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET processing_state = 'enqueued', lease_token = NULL, lease_until = NULL, updated_at = %s WHERE event_id = %s AND attempt_count = %d AND (processing_state IN ('received','enqueued','retrying') OR (processing_state = 'processing' AND lease_until <= %s))", $this->table(), \gmdate('Y-m-d H:i:s', $now), $event_id, $attempt, \gmdate('Y-m-d H:i:s', $now)));
        if (\false === $saved) {
            throw new Error('webhook_storage_unavailable', \true);
        }
    }
    /**
     * Atomically claims one exact attempt or one expired lease.
     *
     * @param string $event_id  Typed Event ID.
     * @param int    $attempt   Exact attempt.
     * @param string $token     Random lease token.
     * @param int    $now       Current Unix time.
     * @param int    $lease_secs Lease duration.
     * @return array<string, mixed>|null
     * @throws Error On storage failure.
     */
    public function claim(string $event_id, int $attempt, string $token, int $now, int $lease_secs) : ?array
    {
        $now_sql = \gmdate('Y-m-d H:i:s', $now);
        $lease_sql = \gmdate('Y-m-d H:i:s', $now + $lease_secs);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One guarded update is the durable worker lease boundary.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET processing_state = 'processing', lease_token = %s, lease_until = %s, next_attempt_at = NULL, updated_at = %s WHERE event_id = %s AND attempt_count = %d AND ((processing_state IN ('received','enqueued','retrying') AND (next_attempt_at IS NULL OR next_attempt_at <= %s)) OR (processing_state = 'processing' AND lease_until <= %s))", $this->table(), $token, $lease_sql, $now_sql, $event_id, $attempt, $now_sql, $now_sql));
        if (\false === $saved) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        if (0 === $saved) {
            return null;
        }
        $row = $this->find($event_id);
        return null !== $row && \hash_equals($token, (string) $row['lease_token']) ? $row : null;
    }
    /**
     * Finalizes one claimed attempt as succeeded.
     *
     * @param string $event_id Typed Event ID.
     * @param int    $attempt  Exact attempt.
     * @param string $token    Lease token.
     * @param string $outcome  Safe outcome code.
     * @param int    $now      Current Unix time.
     * @throws Error When the guarded finalization fails.
     */
    public function succeed(string $event_id, int $attempt, string $token, string $outcome, int $now) : void
    {
        $this->finish_claim($event_id, $attempt, $token, 'succeeded', $attempt, $outcome, null, $now);
    }
    /**
     * Finalizes one claimed attempt as retrying.
     *
     * @param string $event_id Typed Event ID.
     * @param int    $attempt  Current attempt.
     * @param string $token    Lease token.
     * @param string $outcome  Safe outcome code.
     * @param int    $run_at   Next Unix run time.
     * @param int    $now      Current Unix time.
     * @throws Error When the guarded transition fails.
     */
    public function retry(string $event_id, int $attempt, string $token, string $outcome, int $run_at, int $now) : void
    {
        $this->finish_claim($event_id, $attempt, $token, 'retrying', $attempt + 1, $outcome, $run_at, $now);
    }
    /**
     * Returns one claimed attempt to `retrying` without consuming it, for a wait that is not a failure.
     *
     * @param string $event_id Typed Event ID.
     * @param int    $attempt  Current attempt, kept for the next run.
     * @param string $token    Lease token.
     * @param string $outcome  Safe outcome code.
     * @param int    $run_at   Next Unix run time.
     * @param int    $now      Current Unix time.
     * @throws Error When the guarded transition fails.
     */
    public function defer(string $event_id, int $attempt, string $token, string $outcome, int $run_at, int $now) : void
    {
        $this->finish_claim($event_id, $attempt, $token, 'retrying', $attempt, $outcome, $run_at, $now);
    }
    /**
     * Lists unfinished events whose next run is due and that may have lost their action: least
     * recently touched first, so rows the sweep has just rescheduled leave the front of the batch.
     *
     * @param int $now   Current Unix time.
     * @param int $limit Requested batch size, capped at 100.
     * @return array<int, array<string, mixed>>
     * @throws Error When storage is unavailable.
     */
    public function due(int $now, int $limit = 100) : array
    {
        $now_sql = \gmdate('Y-m-d H:i:s', $now);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded repair read of the plugin-owned Inbox.
        $rows = $this->db->get_results($this->db->prepare("SELECT event_id, attempt_count, next_attempt_at FROM %i WHERE (processing_state IN ('received','enqueued','retrying') AND (next_attempt_at IS NULL OR next_attempt_at <= %s)) OR (processing_state = 'processing' AND lease_until <= %s) ORDER BY updated_at ASC, id ASC LIMIT %d", $this->table(), $now_sql, $now_sql, \max(1, \min(100, $limit))), ARRAY_A);
        if ('' !== $this->db->last_error) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        return \is_array($rows) ? $rows : array();
    }
    /**
     * Finalizes one claimed attempt as failed.
     *
     * @param string $event_id Typed Event ID.
     * @param int    $attempt  Exact attempt.
     * @param string $token    Lease token.
     * @param string $outcome  Safe outcome code.
     * @param int    $now      Current Unix time.
     * @throws Error When the guarded finalization fails.
     */
    public function fail(string $event_id, int $attempt, string $token, string $outcome, int $now) : void
    {
        $this->finish_claim($event_id, $attempt, $token, 'failed', $attempt, $outcome, null, $now);
    }
    /**
     * Deletes one bounded batch of terminal events older than the cutoff.
     *
     * @param int $cutoff Exclusive Unix timestamp cutoff.
     * @param int $limit  Requested batch size, capped at 1000.
     * @return int Deleted row count.
     * @throws Error When storage is unavailable.
     */
    public function prune_terminal_before(int $cutoff, int $limit = 1000) : int
    {
        $limit = \max(1, \min(1000, $limit));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded retention applies only to terminal Inbox rows.
        $deleted = $this->db->query($this->db->prepare("DELETE FROM %i WHERE processing_state IN ('succeeded','failed') AND updated_at < %s ORDER BY updated_at ASC LIMIT %d", $this->table(), \gmdate('Y-m-d H:i:s', $cutoff), $limit));
        if (\false === $deleted) {
            throw new Error('webhook_storage_unavailable', \true);
        }
        return $deleted;
    }
    /**
     * Applies one guarded terminal or retry transition.
     *
     * @param string   $event_id Typed Event ID.
     * @param int      $attempt  Current attempt.
     * @param string   $token    Lease token.
     * @param string   $state    Target state.
     * @param int      $next_attempt Attempt the row keeps for its next run.
     * @param string   $outcome  Safe outcome code.
     * @param int|null $run_at   Next Unix run time.
     * @param int      $now      Current Unix time.
     * @throws Error When storage fails or the lease is no longer owned.
     */
    private function finish_claim(string $event_id, int $attempt, string $token, string $state, int $next_attempt, string $outcome, ?int $run_at, int $now) : void
    {
        $next_sql = null === $run_at ? '' : \gmdate('Y-m-d H:i:s', $run_at);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lease token and attempt make finalization monotonic.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET processing_state = %s, attempt_count = %d, lease_token = NULL, lease_until = NULL, outcome = %s, next_attempt_at = NULLIF(%s, \'\'), updated_at = %s WHERE event_id = %s AND processing_state = \'processing\' AND attempt_count = %d AND lease_token = %s', $this->table(), $state, $next_attempt, $outcome, $next_sql, \gmdate('Y-m-d H:i:s', $now), $event_id, $attempt, $token));
        if (1 !== $saved) {
            throw new Error('webhook_claim_lost', \true);
        }
    }
    /** Returns the site-prefixed Inbox table name. */
    private function table() : string
    {
        return $this->db->prefix . 'tlypay_givewp_webhook_event';
    }
}

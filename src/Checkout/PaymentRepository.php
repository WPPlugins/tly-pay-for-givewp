<?php

/**
 * Durable Payment creation intents and immutable associations.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use TlyPay\GiveWp\Api\Error;
/**
 * Keeps deduplication independent of GiveWP order storage.
 */
class PaymentRepository
{
    public const SCHEMA_OPTION = 'tlypay_givewp_payment_schema_version';
    public const SCHEMA_VERSION = '1';
    /** Age after which a schedule claim without a started action may be claimed again. */
    private const SCHEDULE_CLAIM_SECS = 300;
    /** Batch size of the `creating` intents read for one order number. */
    public const ORDER_REF_BATCH = 10;
    /**
     * Creates the repository using the current WordPress database.
     *
     * @param \wpdb $db WordPress database connection.
     */
    public function __construct(private readonly \wpdb $db)
    {
    }
    /**
     * Installs the table once per schema version.
     *
     * @throws Error When the schema cannot be persisted.
     */
    public function install() : void
    {
        if (self::SCHEMA_VERSION === get_option(self::SCHEMA_OPTION)) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $this->db->prefix . 'tlypay_givewp_payment';
        $collation = $this->db->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (\n id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n order_id bigint(20) unsigned NOT NULL,\n attempt_no int unsigned NOT NULL,\n order_ref varchar(191) DEFAULT NULL,\n idempotency_key varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n request_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n request_json longtext NOT NULL,\n store_ref varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n environment varchar(16) NOT NULL,\n source_decimals int unsigned NOT NULL,\n payment_id varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,\n creation_err varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,\n status varchar(32) DEFAULT NULL,\n status_version bigint(20) unsigned DEFAULT NULL,\n claimed_status varchar(32) DEFAULT NULL,\n claimed_status_version bigint(20) unsigned DEFAULT NULL,\n claim_token char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,\n claim_expires_at datetime DEFAULT NULL,\n recovery_required tinyint(1) unsigned NOT NULL DEFAULT 0,\n recovery_attempt tinyint unsigned NOT NULL DEFAULT 0,\n recovery_scheduled tinyint(1) unsigned NOT NULL DEFAULT 0,\n recovery_scheduled_at datetime DEFAULT NULL,\n cancel_required tinyint(1) unsigned NOT NULL DEFAULT 0,\n cancel_attempt tinyint unsigned NOT NULL DEFAULT 0,\n cancel_scheduled tinyint(1) unsigned NOT NULL DEFAULT 0,\n cancel_scheduled_at datetime DEFAULT NULL,\n reconcile_required tinyint(1) unsigned NOT NULL DEFAULT 0,\n reconcile_attempt tinyint unsigned NOT NULL DEFAULT 0,\n reconcile_scheduled tinyint(1) unsigned NOT NULL DEFAULT 0,\n reconcile_scheduled_at datetime DEFAULT NULL,\n cancel_projection tinyint(1) unsigned NOT NULL DEFAULT 0,\n created_at datetime NOT NULL,\n updated_at datetime NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY order_attempt (order_id,attempt_no),\n UNIQUE KEY idempotency_key (idempotency_key),\n UNIQUE KEY payment_id (payment_id),\n KEY order_ref (order_ref)\n) {$collation};");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify durable uniqueness before marking the schema installed.
        $indexes = $this->db->get_results($this->db->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
        $unique = array();
        foreach ($indexes ?? array() as $index) {
            if (0 === (int) $index['Non_unique']) {
                $unique[$index['Key_name']][(int) $index['Seq_in_index']] = $index['Column_name'];
            }
        }
        foreach (array('order_attempt' => array(1 => 'order_id', 2 => 'attempt_no'), 'idempotency_key' => array(1 => 'idempotency_key'), 'payment_id' => array(1 => 'payment_id')) as $name => $columns) {
            if (($unique[$name] ?? null) !== $columns) {
                throw new Error('payment_storage_unavailable', \true);
            }
        }
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, \false);
    }
    /**
     * Reads the only attempt supported by the creation slice.
     *
     * @param int $order_id GiveWP order ID.
     * @return array<string, mixed>|null
     * @throws Error When storage is unavailable.
     * @phpstan-impure
     */
    public function find_by_order(int $order_id) : ?array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable plugin state must bypass object caches.
        $row = $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE order_id = %d AND attempt_no = 1', $this->db->prefix . 'tlypay_givewp_payment', $order_id), ARRAY_A);
        if ('' !== $this->db->last_error) {
            throw new Error('payment_storage_unavailable', \true);
        }
        return $row;
    }
    /**
     * Lists the `creating` intents of one Store created with one customer-visible order number,
     * newest first.
     *
     * The number is the exact `order_ref` sent to Core, so a Webhook resolves the intent of its
     * Payment without interpreting the number as an order ID. Several orders can carry the same
     * number (a numbering plugin reset, a restored database), so every candidate is returned.
     *
     * @param string $order_ref Order number as sent in the creation request.
     * @param string $store_ref Store the intents were created for.
     * @param int    $before_id Only intents with a lower row ID, to page past an earlier batch; 0 for the newest.
     * @return array<int, array<string, mixed>> At most ORDER_REF_BATCH rows.
     * @throws Error When storage is unavailable.
     * @phpstan-impure
     */
    public function creating_by_order_ref(string $order_ref, string $store_ref, int $before_id = 0) : array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable plugin state must bypass object caches.
        $rows = $this->db->get_results($this->db->prepare('SELECT * FROM %i WHERE order_ref = %s AND store_ref = %s AND attempt_no = 1 AND payment_id IS NULL AND creation_err IS NULL AND (%d = 0 OR id < %d) ORDER BY id DESC LIMIT %d', $this->db->prefix . 'tlypay_givewp_payment', $order_ref, $store_ref, $before_id, $before_id, self::ORDER_REF_BATCH), ARRAY_A);
        if ('' !== $this->db->last_error) {
            throw new Error('payment_storage_unavailable', \true);
        }
        return \is_array($rows) ? $rows : array();
    }
    /**
     * Reads a Payment association by its public ID.
     *
     * @param string $payment_id Public Payment ID.
     * @return array<string, mixed>|null
     * @throws Error When storage is unavailable.
     * @phpstan-impure
     */
    public function find_by_payment(string $payment_id) : ?array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable Payment association must bypass object caches.
        $row = $this->db->get_row($this->db->prepare('SELECT * FROM %i WHERE payment_id = %s', $this->db->prefix . 'tlypay_givewp_payment', $payment_id), ARRAY_A);
        if ('' !== $this->db->last_error) {
            throw new Error('payment_storage_unavailable', \true);
        }
        return $row;
    }
    /**
     * Atomically claims one authoritative version before GiveWP hooks run.
     *
     * @param string $payment_id Public Payment ID.
     * @param string $status      Authoritative status.
     * @param int    $version     Authoritative status version.
     * @param string $token       Random claim token.
     * @param int    $now         Current Unix time.
     * @param int    $lease_secs  Claim lease duration.
     * @return string Claim outcome.
     * @throws Error On persistence failure or a version conflict.
     */
    public function claim_authoritative_version(string $payment_id, string $status, int $version, string $token, int $now, int $lease_secs) : string
    {
        $now_sql = \gmdate('Y-m-d H:i:s', $now);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Guarded claim prevents overlapping GiveWP effects without holding a transaction across hooks.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET claimed_status = %s, claimed_status_version = %d, claim_token = %s, claim_expires_at = %s, updated_at = %s WHERE payment_id = %s AND (status_version IS NULL OR status_version < %d) AND (claim_token IS NULL OR claim_expires_at <= %s)', $this->db->prefix . 'tlypay_givewp_payment', $status, $version, $token, \gmdate('Y-m-d H:i:s', $now + $lease_secs), $now_sql, $payment_id, $version, $now_sql));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
        if (1 === $saved) {
            return 'claimed';
        }
        $row = $this->find_by_payment($payment_id);
        if (null === $row) {
            throw new Error('payment_association_missing', \false);
        }
        $current_version = null === $row['status_version'] ? null : (int) $row['status_version'];
        $current_status = null === $row['status'] ? null : (string) $row['status'];
        if (null !== $current_version && $current_version > $version) {
            return 'lower_version';
        }
        if (null !== $current_version && $current_version === $version) {
            if ($current_status !== $status) {
                throw new Error('payment_status_version_conflict', \false);
            }
            return 'duplicate_version';
        }
        if (null !== $row['claimed_status_version'] && (int) $row['claimed_status_version'] === $version && (string) $row['claimed_status'] !== $status) {
            throw new Error('payment_status_version_conflict', \false);
        }
        return 'claim_busy';
    }
    /**
     * Finalizes one owned authoritative claim.
     *
     * @param string $payment_id Public Payment ID.
     * @param string $status      Authoritative status.
     * @param int    $version     Authoritative status version.
     * @param string $token       Claim token.
     * @return string Finalization outcome.
     * @throws Error On persistence failure or a lost claim.
     */
    public function finalize_authoritative_version(string $payment_id, string $status, int $version, string $token) : string
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Token ownership atomically publishes the completed GiveWP effect.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET status = %s, status_version = %d, cancel_required = IF(%s = \'open\', cancel_required, 0), recovery_required = IF(%s IN (\'paid\', \'overpaid\', \'expired\', \'cancelled\', \'review_required\'), 0, recovery_required), recovery_scheduled = IF(%s IN (\'paid\', \'overpaid\', \'expired\', \'cancelled\', \'review_required\'), 0, recovery_scheduled), claimed_status = NULL, claimed_status_version = NULL, claim_token = NULL, claim_expires_at = NULL, updated_at = %s WHERE payment_id = %s AND claimed_status = %s AND claimed_status_version = %d AND claim_token = %s AND (status_version IS NULL OR status_version < %d)', $this->db->prefix . 'tlypay_givewp_payment', $status, $version, $status, $status, $status, \gmdate('Y-m-d H:i:s'), $payment_id, $status, $version, $token, $version));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
        if (1 === $saved) {
            return 'applied';
        }
        $row = $this->find_by_payment($payment_id);
        if (null !== $row && (int) $row['status_version'] === $version && (string) $row['status'] === $status) {
            return 'already_finalized';
        }
        throw new Error('payment_claim_lost', \true);
    }
    /**
     * Releases one owned claim after a recoverable transition failure.
     *
     * @param string $payment_id Public Payment ID.
     * @param int    $version     Claimed status version.
     * @param string $token       Claim token.
     * @throws Error On storage failure.
     */
    public function release_authoritative_claim(string $payment_id, int $version, string $token) : void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Expected version and token cannot release another worker's claim.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET claimed_status = NULL, claimed_status_version = NULL, claim_token = NULL, claim_expires_at = NULL, updated_at = %s WHERE payment_id = %s AND claimed_status_version = %d AND claim_token = %s', $this->db->prefix . 'tlypay_givewp_payment', \gmdate('Y-m-d H:i:s'), $payment_id, $version, $token));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
    }
    /**
     * Inserts before I/O and reads the winner of the unique order-attempt race.
     *
     * @param int                  $order_id GiveWP order ID.
     * @param string               $store_ref Verified Store identity.
     * @param int                  $decimals Verified Store precision.
     * @param array<string, mixed> $request Exact public creation body.
     * @return array<string, mixed>
     * @throws Error On storage failure or a changed creation intent.
     */
    public function establish(int $order_id, string $store_ref, int $decimals, array $request) : array
    {
        $json = wp_json_encode($request, \JSON_UNESCAPED_SLASHES);
        $order_ref = $request['order_ref'] ?? null;
        if (\false === $json || $order_id <= 0 || '' === $store_ref || !\is_string($order_ref) || '' === $order_ref || \strlen($order_ref) > 191) {
            throw new Error('invalid_creation_intent', \false);
        }
        $hash = \hash('sha256', $json);
        $key = 'gv_' . \bin2hex(\random_bytes(24));
        $now = \gmdate('Y-m-d H:i:s');
        // A no-op duplicate update never replaces the first persisted request or key, so a concurrent loser's key is discarded unsent.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic insert into the plugin-owned deduplication table.
        $saved = $this->db->query($this->db->prepare('INSERT INTO %i (order_id, attempt_no, order_ref, idempotency_key, request_hash, request_json, store_ref, environment, source_decimals, created_at, updated_at) VALUES (%d, 1, %s, %s, %s, %s, %s, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE id = id', $this->db->prefix . 'tlypay_givewp_payment', $order_id, $order_ref, $key, $hash, $json, $store_ref, 'live', $decimals, $now, $now));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
        $accepted = array($json);
        if (\array_key_exists('client_ref', $request)) {
            // Intents persisted before client_ref was sent keep their original body and idempotent outcome.
            unset($request['client_ref']);
            $accepted[] = wp_json_encode($request, \JSON_UNESCAPED_SLASHES);
        }
        $row = $this->find_by_order($order_id);
        if (null === $row || !\in_array($row['request_json'], $accepted, \true) || !\hash_equals((string) $row['request_hash'], \hash('sha256', (string) $row['request_json'])) || $store_ref !== $row['store_ref'] || 'live' !== $row['environment'] || $decimals !== (int) $row['source_decimals']) {
            throw new Error('payment_intent_conflict', \false);
        }
        return $row;
    }
    /**
     * Saves an immutable association, permitting identical concurrent responses.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $request_hash Original intent hash.
     * @param string $payment_id Validated public Payment ID.
     * @return array<string, mixed>
     * @throws Error On persistence failure or conflicting Payment identity.
     */
    public function associate(int $order_id, string $request_hash, string $payment_id) : array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Conditional write protects the immutable association.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET cancel_attempt = IF(payment_id IS NULL, 0, cancel_attempt), payment_id = %s, creation_err = NULL, recovery_required = 1, updated_at = %s WHERE order_id = %d AND attempt_no = 1 AND request_hash = %s AND (payment_id IS NULL OR payment_id = %s)', $this->db->prefix . 'tlypay_givewp_payment', $payment_id, \gmdate('Y-m-d H:i:s'), $order_id, $request_hash, $payment_id));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
        $row = $this->find_by_order($order_id);
        if (null === $row || $payment_id !== $row['payment_id'] || !\hash_equals($request_hash, (string) $row['request_hash'])) {
            throw new Error('payment_association_conflict', \false);
        }
        return $row;
    }
    /**
     * Ends an unbound intent after a definitive rejection; it is never replayed in the background.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $err      Stable rejection code.
     * @throws Error On storage failure.
     */
    public function fail_creation(int $order_id, string $err) : void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only an unbound intent can be definitively rejected.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET creation_err = %s, cancel_required = 0, recovery_required = 0, updated_at = %s WHERE order_id = %d AND attempt_no = 1 AND payment_id IS NULL', $this->db->prefix . 'tlypay_givewp_payment', $err, \gmdate('Y-m-d H:i:s'), $order_id));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
    }
    /**
     * Suspend retries without dropping the cancellation. A late binding wakes the worker.
     *
     * @param int         $order_id Donation ID.
     * @param string|null $payment_id Binding the failed worker saw.
     * @throws Error When the cancellation cannot be retained.
     */
    public function suspend_cancel(int $order_id, ?string $payment_id) : void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A stale unbound worker must not suspend a newly bound Payment.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET cancel_attempt = %d, updated_at = %s WHERE order_id = %d AND attempt_no = 1 AND cancel_required = 1 AND COALESCE(payment_id, '') = %s", $this->db->prefix . 'tlypay_givewp_payment', \TlyPay\GiveWp\Checkout\ActionProcessor::cancel_attempt_limit(), \gmdate('Y-m-d H:i:s'), $order_id, $payment_id ?? ''));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
    }
    /** Marks one order action as durably required.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     * @throws Error On storage failure.
     */
    public function require_action(int $order_id, string $kind) : void
    {
        $columns = $this->action_columns($kind);
        // An unbound intent can still receive an in-flight creation response.
        $subject = \in_array($kind, array('recovery', 'cancel'), \true) ? '(payment_id IS NOT NULL OR creation_err IS NULL)' : 'payment_id IS NOT NULL';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable intent must exist before WordPress cron I/O.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET {$columns['attempt']} = IF({$columns['required']} = 0, 0, {$columns['attempt']}), {$columns['required']} = 1, updated_at = %s WHERE order_id = %d AND attempt_no = 1 AND {$subject}", $this->db->prefix . 'tlypay_givewp_payment', \gmdate('Y-m-d H:i:s'), $order_id));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
    }
    /** Claims responsibility for creating one pending action.
     *
     * The claim records when the action is due. It stays live until then and for the claim window
     * after it, so neither another request nor the repair schedules the action earlier, for example
     * before a server-announced `Retry-After` has passed.
     *
     * @param int      $order_id GiveWP order ID.
     * @param string   $kind     Durable action kind.
     * @param int|null $run_at   Unix time the action is due; now when omitted.
     * @throws Error On storage failure.
     */
    public function claim_action_schedule(int $order_id, string $kind, ?int $run_at = null) : bool
    {
        $columns = $this->action_columns($kind);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic flag serializes WordPress cron creation.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET {$columns['scheduled']} = 1, {$columns['scheduled_at']} = %s, updated_at = %s WHERE order_id = %d AND attempt_no = 1 AND {$columns['required']} = 1 AND ({$columns['scheduled']} = 0 OR {$columns['scheduled_at']} <= %s)", $this->db->prefix . 'tlypay_givewp_payment', \gmdate('Y-m-d H:i:s', $run_at ?? \time()), \gmdate('Y-m-d H:i:s'), $order_id, \gmdate('Y-m-d H:i:s', \time() - self::SCHEDULE_CLAIM_SECS)));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
        return 1 === $saved;
    }
    /** Releases a failed scheduling claim.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     * @throws Error On storage failure.
     */
    public function release_action_schedule(int $order_id, string $kind) : void
    {
        $columns = $this->action_columns($kind);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Repairs only the order-owned schedule flag.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET {$columns['scheduled']} = 0, {$columns['scheduled_at']} = NULL, updated_at = %s WHERE order_id = %d AND attempt_no = 1", $this->db->prefix . 'tlypay_givewp_payment', \gmdate('Y-m-d H:i:s'), $order_id));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
    }
    /** Starts a required action and returns its durable attempt.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     */
    public function begin_action(int $order_id, string $kind) : ?int
    {
        $columns = $this->action_columns($kind);
        $this->release_action_schedule($order_id, $kind);
        $row = $this->find_by_order($order_id);
        if (null === $row || 1 !== (int) $row[$columns['required']]) {
            return null;
        }
        $attempt = (int) $row[$columns['attempt']];
        return 'cancel' === $kind && $attempt >= \TlyPay\GiveWp\Checkout\ActionProcessor::cancel_attempt_limit() ? null : $attempt;
    }
    /** Advances an owned action attempt after failure.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     * @param int    $attempt  Expected attempt.
     * @throws Error On storage failure.
     */
    public function advance_action(int $order_id, string $kind, int $attempt) : bool
    {
        $columns = $this->action_columns($kind);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Exact attempt prevents stale workers from advancing twice.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET {$columns['attempt']} = %d, updated_at = %s WHERE order_id = %d AND attempt_no = 1 AND {$columns['required']} = 1 AND {$columns['attempt']} = %d", $this->db->prefix . 'tlypay_givewp_payment', $attempt + 1, \gmdate('Y-m-d H:i:s'), $order_id, $attempt));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
        return 1 === $saved;
    }
    /** Clears a completed or exhausted action.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $kind     Durable action kind.
     * @throws Error On storage failure.
     */
    public function complete_action(int $order_id, string $kind) : void
    {
        $columns = $this->action_columns($kind);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Terminal action state is plugin-owned durable data.
        $saved = $this->db->query($this->db->prepare("UPDATE %i SET {$columns['required']} = 0, {$columns['scheduled']} = 0, {$columns['scheduled_at']} = NULL, updated_at = %s WHERE order_id = %d AND attempt_no = 1", $this->db->prefix . 'tlypay_givewp_payment', \gmdate('Y-m-d H:i:s'), $order_id));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
    }
    /**
     * Returns at most 100 associations and due `creating` intents whose action may need scheduling.
     *
     * Only rows without a live schedule claim qualify: a required action whose claim is missing or
     * whose action was due longer ago than the claim window. A repair refreshes the claim of an action
     * that is still pending, so such rows leave the batch for that window and later rows are reached,
     * and an action due later (after a `Retry-After`) is never scheduled early.
     *
     * @param int $created_before Unix time; `creating` intents created at or before it are due.
     * @return array<int, array<string, mixed>>
     * @throws Error On storage failure.
     */
    public function recovery_repairs(int $created_before) : array
    {
        $stale = \gmdate('Y-m-d H:i:s', \time() - self::SCHEDULE_CLAIM_SECS);
        $limit = \TlyPay\GiveWp\Checkout\ActionProcessor::cancel_attempt_limit();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded crash-gap repair reads pending work and unapplied creation rejections.
        $rows = $this->db->get_results($this->db->prepare("SELECT * FROM %i AS intent WHERE attempt_no = 1 AND (\n\t\t\t\t\t(payment_id IS NOT NULL AND (\n\t\t\t\t\t\t(recovery_required = 1 AND (status IS NULL OR status NOT IN ('paid','overpaid','expired','cancelled','review_required')) AND (recovery_scheduled = 0 OR recovery_scheduled_at <= %s))\n\t\t\t\t\t\tOR (cancel_required = 1 AND cancel_attempt < %d AND (cancel_scheduled = 0 OR cancel_scheduled_at <= %s))\n\t\t\t\t\t\tOR (reconcile_required = 1 AND (reconcile_scheduled = 0 OR reconcile_scheduled_at <= %s))\n\t\t\t\t\t)) OR (payment_id IS NULL AND creation_err IS NOT NULL AND EXISTS (\n\t\t\t\t\t\tSELECT 1 FROM %i WHERE ID = intent.order_id AND post_type = 'give_payment' AND post_status = 'pending'\n\t\t\t\t\t)) OR (payment_id IS NULL AND creation_err IS NULL AND created_at <= %s AND (\n\t\t\t\t\t\t(cancel_required = 1 AND cancel_attempt < %d AND (cancel_scheduled = 0 OR cancel_scheduled_at <= %s))\n\t\t\t\t\t\tOR (cancel_required = 0 AND (recovery_scheduled = 0 OR recovery_scheduled_at <= %s))\n\t\t\t\t\t))\n\t\t\t\t) ORDER BY updated_at ASC, id ASC LIMIT 100", $this->db->prefix . 'tlypay_givewp_payment', $stale, $limit, $stale, $stale, $this->db->posts, \gmdate('Y-m-d H:i:s', $created_before), $limit, $stale, $stale), ARRAY_A);
        if ('' !== $this->db->last_error) {
            throw new Error('payment_storage_unavailable', \true);
        }
        return \is_array($rows) ? $rows : array();
    }
    /** Marks a remote cancellation projection before GiveWP hooks run.
     *
     * @param int $order_id GiveWP order ID.
     */
    public function mark_cancel_projection(int $order_id) : void
    {
        $this->set_cancel_projection($order_id, 1);
    }
    /** Consumes a remote cancellation projection marker.
     *
     * @param int $order_id GiveWP order ID.
     * @throws Error On storage failure.
     */
    public function consume_cancel_projection(int $order_id) : bool
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic consume prevents cancellation echo.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET cancel_projection = 0, updated_at = %s WHERE order_id = %d AND attempt_no = 1 AND cancel_projection = 1', $this->db->prefix . 'tlypay_givewp_payment', \gmdate('Y-m-d H:i:s'), $order_id));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
        return 1 === $saved;
    }
    /** Clears a projection marker when no status hook consumed it.
     *
     * @param int $order_id GiveWP order ID.
     */
    public function clear_cancel_projection(int $order_id) : void
    {
        $this->set_cancel_projection($order_id, 0);
    }
    /** Returns validated column names for one action kind.
     *
     * @param string $kind Durable action kind.
     * @return array{required: string, attempt: string, scheduled: string, scheduled_at: string}
     * @throws Error For an unknown action kind.
     */
    private function action_columns(string $kind) : array
    {
        return match ($kind) {
            'recovery' => array('required' => 'recovery_required', 'attempt' => 'recovery_attempt', 'scheduled' => 'recovery_scheduled', 'scheduled_at' => 'recovery_scheduled_at'),
            'cancel' => array('required' => 'cancel_required', 'attempt' => 'cancel_attempt', 'scheduled' => 'cancel_scheduled', 'scheduled_at' => 'cancel_scheduled_at'),
            'reconcile' => array('required' => 'reconcile_required', 'attempt' => 'reconcile_attempt', 'scheduled' => 'reconcile_scheduled', 'scheduled_at' => 'reconcile_scheduled_at'),
            default => throw new Error('invalid_payment_action', \false),
        };
        //end match
    }
    /** Sets the durable cancellation projection marker.
     *
     * @param int $order_id GiveWP order ID.
     * @param int $value    Marker value.
     * @throws Error On storage failure.
     */
    private function set_cancel_projection(int $order_id, int $value) : void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Marker coordinates repository and GiveWP hooks.
        $saved = $this->db->query($this->db->prepare('UPDATE %i SET cancel_projection = %d, updated_at = %s WHERE order_id = %d AND attempt_no = 1', $this->db->prefix . 'tlypay_givewp_payment', $value, \gmdate('Y-m-d H:i:s'), $order_id));
        if (\false === $saved) {
            throw new Error('payment_storage_unavailable', \true);
        }
    }
}

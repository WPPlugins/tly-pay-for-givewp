<?php

/**
 * Signed Webhook receiver.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Webhook;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Checkout\CreationService;
use TlyPay\GiveWp\Checkout\PaymentRepository;
use TlyPay\GiveWp\Config\ClientRef;
use TlyPay\GiveWp\Config\Repository;
/**
 * Verifies events, keeps only this site's Payments, and enqueues them without applying order transitions.
 *
 * Every endpoint of the Store receives every Payment event, so events created elsewhere are acknowledged
 * without being stored.
 */
final class Controller
{
    public const ACTION_HOOK = 'tlypay_givewp_process_webhook_event';
    private const MAX_BODY_BYTES = 65536;
    private const TIMESTAMP_TOLERANCE_SECS = 300;
    /**
     * Time for creation replays inside one delivery. TLY Pay waits 10 seconds for an answer; work left
     * over is stored with the event and finished by the background worker.
     */
    private const REPLAY_BUDGET_SECS = 5;
    /**
     * Current Unix time provider.
     *
     * @var callable(): int
     */
    private $clock;
    /**
     * Unique Action Scheduler enqueue function.
     *
     * @var callable(string, int, int): bool
     */
    private $scheduler;
    /**
     * Stored active connection.
     *
     * @var Repository
     */
    private Repository $connection_repository;
    /**
     * Durable Event Inbox.
     *
     * @var EventInbox
     */
    private \TlyPay\GiveWp\Webhook\EventInbox $inbox;
    /**
     * Durable Payment intents and associations.
     *
     * @var PaymentRepository
     */
    private PaymentRepository $payments;
    /**
     * Replays `creating` intents whose response was lost.
     *
     * @var CreationService
     */
    private CreationService $creation;
    /**
     * Monotonic seconds for the replay budget.
     *
     * @var callable(): float
     */
    private $timer;
    /**
     * Binds verification, persistence, time, and scheduling dependencies.
     *
     * @param Repository|null                       $connection_repository  Stored active connection.
     * @param EventInbox|null                       $inbox     Durable Event Inbox.
     * @param PaymentRepository|null                $payments  Durable Payment intents and associations.
     * @param callable(): int|null                  $clock     Current Unix time provider.
     * @param callable(string, int, int): bool|null $scheduler Unique action repair function.
     * @param CreationService|null                  $creation  Creation replay service.
     * @param callable(): float|null                $timer     Monotonic seconds for the replay budget.
     */
    public function __construct(?Repository $connection_repository = null, ?\TlyPay\GiveWp\Webhook\EventInbox $inbox = null, ?PaymentRepository $payments = null, ?callable $clock = null, ?callable $scheduler = null, ?CreationService $creation = null, ?callable $timer = null)
    {
        global $wpdb;
        $this->connection_repository = $connection_repository ?? new Repository();
        $this->inbox = $inbox ?? new \TlyPay\GiveWp\Webhook\EventInbox($wpdb);
        $this->payments = $payments ?? new PaymentRepository($wpdb);
        $this->creation = $creation ?? new CreationService($this->payments, $this->connection_repository, new Client());
        $this->clock = $clock ?? static fn(): int => \time();
        $this->timer = $timer ?? static fn(): float => \microtime(\true);
        $this->scheduler = $scheduler ?? function (string $event_id, int $attempt, int $run_at) : bool {
            $args = array($event_id, $attempt);
            return \false !== wp_next_scheduled(self::ACTION_HOOK, $args) || \true === wp_schedule_single_event($run_at, self::ACTION_HOOK, $args) || \false !== wp_next_scheduled(self::ACTION_HOOK, $args);
        };
    }
    /** Registers the dedicated server-to-server route. */
    public function register() : void
    {
        add_filter('rest_pre_serve_request', array($this, 'serve_exact'), 10, 2);
        register_rest_route('tlypay-givewp/v1', '/webhook', array(array('methods' => 'GET', 'callback' => array($this, 'readiness'), 'permission_callback' => '__return_true'), array('methods' => 'POST', 'callback' => array($this, 'receive'), 'permission_callback' => '__return_true')));
    }
    /**
     * Prints a signed connection check answer byte for byte; other responses are served by WordPress.
     *
     * @param bool  $served Whether another filter already served the request.
     * @param mixed $result Response about to be served.
     */
    public function serve_exact(bool $served, mixed $result) : bool
    {
        if ($served || !$result instanceof \TlyPay\GiveWp\Webhook\ExactResponse) {
            return $served;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact JSON answer of a server-to-server request; its signature covers these bytes.
        echo $result->raw_body;
        return \true;
    }
    /** Proves that the exact pretty REST route resolves to this plugin. */
    public function readiness() : \WP_REST_Response
    {
        return new \WP_REST_Response(null, 204, array('X-TLY-Webhook-Route' => 'ready'));
    }
    /**
     * Verifies and durably accepts one event.
     *
     * @param \WP_REST_Request $request Exact inbound request.
     */
    public function receive(\WP_REST_Request $request) : \WP_REST_Response
    {
        $content_type = \strtolower(\trim((string) $request->get_header('content-type')));
        $raw = $request->get_body();
        if ('application/json' !== $content_type) {
            return $this->error_response('invalid_content_type', 415, \false);
        }
        if ('' === $raw || \strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->error_response('invalid_webhook_body', \strlen($raw) > self::MAX_BODY_BYTES ? 413 : 400, \false);
        }
        $event_id = \trim((string) $request->get_header('x-tly-webhook-id'));
        $timestamp = \trim((string) $request->get_header('x-tly-webhook-timestamp'));
        $signature = \trim((string) $request->get_header('x-tly-webhook-signature'));
        if (!\TlyPay\GiveWp\Webhook\Event::event_id_is_valid($event_id) || 1 !== \preg_match('/\\A(?:0|[1-9][0-9]*)\\z/D', $timestamp) || 1 !== \preg_match('/\\Av1=[0-9a-f]{64}\\z/D', $signature)) {
            return $this->error_response('invalid_webhook_headers', 401, \false);
        }
        $now = ($this->clock)();
        if (\abs($now - (int) $timestamp) > self::TIMESTAMP_TOLERANCE_SECS) {
            return $this->error_response('webhook_timestamp_out_of_range', 401, \false);
        }
        $connection = $this->connection_repository->get();
        if ('live' !== $connection['environment'] || \true !== $connection['webhook_ready'] || '' === $connection['endpoint_ref'] || '' === $connection['store_ref']) {
            // A disconnected site keeps receiving until it reconnects; retries must not count as permanent rejection.
            return $this->error_response('webhook_connection_unavailable', 503, \true);
        }
        $expected = \substr($signature, 3);
        $secrets = \array_values(\array_unique(\array_filter(array($connection['webhook_secret'], $connection['pending_webhook_secret']), static fn(mixed $secret): bool => \is_string($secret) && '' !== $secret)));
        $matched = null;
        foreach (\array_slice($secrets, 0, 2) as $secret) {
            $valid = \hash_equals(\hash_hmac('sha256', $timestamp . '.' . $raw, $secret), $expected);
            $matched = null === $matched && $valid ? $secret : $matched;
        }
        if (null === $matched) {
            return $this->error_response('invalid_webhook_signature', 401, \false);
        }
        $event_type = \TlyPay\GiveWp\Webhook\Event::type($raw);
        if (\TlyPay\GiveWp\Webhook\ConnectionCheck::EVENT_TYPE === $event_type) {
            return $this->connection_check($raw, $event_id, $timestamp, $matched, (string) $connection['endpoint_ref']);
        }
        if (null !== $event_type && \TlyPay\GiveWp\Webhook\Event::PAYMENT_UPDATED !== $event_type) {
            // A signed event type this version does not know: acknowledged and ignored, so a newer
            // sender never counts against this site.
            return new \WP_REST_Response(null, 204);
        }
        try {
            $event = \TlyPay\GiveWp\Webhook\Event::parse($raw);
            if ($event_id !== $event['event_id']) {
                return $this->error_response('webhook_identity_mismatch', 400, \false);
            }
            $ownership = $this->ownership($event, (string) $connection['store_ref']);
            if ('retry' === $ownership) {
                return $this->error_response('webhook_payment_pending', 503, \true);
            }
            if ('ignore' === $ownership) {
                return new \WP_REST_Response(null, 204);
            }
            try {
                \TlyPay\GiveWp\Webhook\Event::payment($event);
            } catch (Error $err) {
                \Give\Log\Log::warning(\sprintf('Rejected event %s: its payment fields are malformed.', $event_id));
                return $this->error_response($err->public_code, 400, \false);
            }
            $this->inbox->install();
            $received = $this->inbox->receive($event, \hash('sha256', $raw));
            if ('conflict' === $received['result']) {
                // The same Event ID with other content is a permanent anomaly: keep the stored event, log, acknowledge.
                \Give\Log\Log::warning(\sprintf('Ignored event %s: an event with this ID and other content is already stored.', $event_id));
                return new \WP_REST_Response(null, 204);
            }
            $stored = $received['event'];
            $state = (string) $stored['processing_state'];
            $lease_until = isset($stored['lease_until']) && \is_string($stored['lease_until']) ? \strtotime($stored['lease_until'] . ' UTC') : \false;
            $terminal = \in_array($state, array('succeeded', 'failed'), \true);
            $active = 'processing' === $state && \false !== $lease_until && $lease_until > $now;
            if (!$terminal && !$active) {
                $attempt = (int) $stored['attempt_count'];
                $next_at = isset($stored['next_attempt_at']) && \is_string($stored['next_attempt_at']) ? \strtotime($stored['next_attempt_at'] . ' UTC') : \false;
                $run_at = \false !== $next_at && $next_at > $now ? $next_at : $now;
                if (!($this->scheduler)($event_id, $attempt, $run_at)) {
                    return $this->error_response('webhook_scheduler_unavailable', 503, \true);
                }
                $this->inbox->mark_scheduled($event_id, $attempt, $now);
            }
            return new \WP_REST_Response(null, 204);
        } catch (Error $err) {
            return $this->error_response($err->public_code, $err->retryable ? 503 : 400, $err->retryable);
        }
        //end try
    }
    /**
     * Answers a verified connection check with the site's facts and a signed acknowledgment.
     *
     * @param string $raw          Exact request body.
     * @param string $event_id     Event ID header.
     * @param string $timestamp    Signed timestamp header.
     * @param string $secret       Secret that verified the request.
     * @param string $endpoint_ref Stored Webhook Endpoint ID.
     */
    private function connection_check(string $raw, string $event_id, string $timestamp, string $secret, string $endpoint_ref) : \WP_REST_Response
    {
        try {
            $endpoint = \TlyPay\GiveWp\Webhook\ConnectionCheck::endpoint($raw, $event_id);
        } catch (Error $err) {
            return $this->error_response($err->public_code, 400, \false);
        }
        if (!\hash_equals($endpoint_ref, $endpoint)) {
            return $this->error_response('webhook_identity_mismatch', 400, \false);
        }
        $body = \TlyPay\GiveWp\Webhook\ConnectionCheck::answer($event_id);
        return new \TlyPay\GiveWp\Webhook\ExactResponse($body, 200, array(\TlyPay\GiveWp\Webhook\ConnectionCheck::ACK_HEADER => \TlyPay\GiveWp\Webhook\ConnectionCheck::ack($secret, $timestamp, $event_id, $body)));
    }
    /**
     * Decides from client_ref and local Payments whether this site handles the event.
     *
     * An own unknown Payment replays the `creating` intents of the connected Store stored with its
     * order number (the exact `order_ref` sent to Core), newest first, until one binds the Event's
     * Payment; several orders can share a customer-visible number. The replays share a time budget
     * below TLY Pay's delivery timeout. When it ends before every intent was tried, the event is
     * stored and the background worker continues the replays.
     *
     * @param array<string, mixed> $event     Envelope validated by Event::parse().
     * @param string               $store_ref Connected Store ID.
     * @return string `process`, `retry` while a replay outcome is unknown, or `ignore`.
     * @throws Error When Payment storage is unavailable.
     */
    private function ownership(array $event, string $store_ref) : string
    {
        $client_ref = \TlyPay\GiveWp\Webhook\Event::client_ref($event);
        if (null !== $client_ref && ClientRef::stored() !== $client_ref) {
            return 'ignore';
        }
        $data = $event['data'];
        $payment_id = (string) $data['payment_id'];
        $this->payments->install();
        if (null !== $this->payments->find_by_payment($payment_id)) {
            return 'process';
        }
        if (null === $client_ref) {
            return 'ignore';
        }
        $order_ref = $data['order_ref'] ?? null;
        $outcome = \is_string($order_ref) && '' !== $order_ref ? $this->creation->bind_by_order_ref($order_ref, $store_ref, $payment_id, self::REPLAY_BUDGET_SECS, $this->timer) : 'none';
        // Work this delivery cannot finish (time budget, rejected credentials) is stored for the worker.
        if (\in_array($outcome, array('bound', 'unfinished', 'unavailable'), \true) || null !== $this->payments->find_by_payment($payment_id)) {
            return 'process';
        }
        if ('pending' === $outcome) {
            return 'retry';
        }
        \Give\Log\Log::warning(\sprintf('Ignored event %s: the payment is not bound to a local order.', $event['event_id']));
        return 'ignore';
    }
    /**
     * Returns one sanitized rejection response.
     *
     * @param string $code      Stable public error code.
     * @param int    $status    HTTP status.
     * @param bool   $retryable Whether delivery may retry.
     */
    private function error_response(string $code, int $status, bool $retryable) : \WP_REST_Response
    {
        $headers = $retryable ? array('Retry-After' => '60') : array();
        return new \WP_REST_Response(array('err' => $code, 'msg' => 'Webhook request rejected.', 'retryable' => $retryable), $status, $headers);
    }
}

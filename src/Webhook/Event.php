<?php

/**
 * Signed Webhook event parsing.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Webhook;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
/**
 * Validates a signed event in two steps: the envelope and identity fields before ownership, the
 * Payment business fields only for an Event this site owns. Additional fields are ignored.
 */
final class Event
{
    public const PAYMENT_UPDATED = 'payment.updated';
    private const ENVELOPE_FIELDS = array('schema_version', 'event_id', 'event_type', 'occurred_at', 'data');
    private const DATA_FIELDS = array('payment_id', 'order_ref', 'status', 'status_version', 'source_amount', 'created_at', 'payment_expires_at', 'updated_at');
    /**
     * Parses one payment.updated envelope and the fields ownership depends on.
     *
     * Other installations and direct integrations create Payments with other sources and fields, so
     * the business fields are checked by payment() once the Event is known to belong to this site.
     *
     * @param string $raw Exact request body.
     * @return array<string, mixed>
     * @throws Error When the envelope, the Payment ID, the status version or the `client_ref` type is invalid.
     */
    public static function parse(string $raw) : array
    {
        $event = \json_decode($raw, \true);
        if (!\is_array($event) || !Client::has_fields($event, self::ENVELOPE_FIELDS)) {
            throw new Error('invalid_webhook_envelope', \false);
        }
        if ('1' !== $event['schema_version'] || self::PAYMENT_UPDATED !== $event['event_type'] || !self::event_id_is_valid($event['event_id']) || !\is_array($event['data'])) {
            throw new Error('invalid_webhook_envelope', \false);
        }
        $data = $event['data'];
        $client_ref = $data['client_ref'] ?? null;
        if (!Client::payment_id_is_valid_value($data['payment_id'] ?? null) || !\is_int($data['status_version'] ?? null) || $data['status_version'] < 1 || null !== $client_ref && !\is_string($client_ref)) {
            throw new Error('invalid_webhook_data', \false);
        }
        return $event;
    }
    /**
     * Validates the Payment business fields of an Event this site owns.
     *
     * @param array<string, mixed> $event Envelope returned by parse().
     * @throws Error When a business field is missing or malformed.
     */
    public static function payment(array $event) : void
    {
        $data = $event['data'];
        if (!Client::timestamp_is_valid_value($event['occurred_at']) || !Client::has_fields($data, self::DATA_FIELDS) || null !== $data['order_ref'] && !\is_string($data['order_ref']) || !Client::status_is_valid_value($data['status']) || !Client::source_amount_is_valid_value($data['source_amount']) || !Client::timestamp_is_valid_value($data['created_at']) || !Client::timestamp_is_valid_value($data['payment_expires_at']) || !Client::timestamp_is_valid_value($data['updated_at'])) {
            throw new Error('invalid_webhook_data', \false);
        }
    }
    /**
     * Returns the event type of a JSON envelope, or null when the body carries none.
     *
     * @param string $raw Exact request body.
     */
    public static function type(string $raw) : ?string
    {
        $event = \json_decode($raw, \true);
        return \is_array($event) && \is_string($event['event_type'] ?? null) ? $event['event_type'] : null;
    }
    /**
     * Returns the originating installation reference; historic events omit it.
     *
     * @param array<string, mixed> $event Parsed envelope.
     */
    public static function client_ref(array $event) : ?string
    {
        $value = $event['data']['client_ref'] ?? null;
        return \is_string($value) ? $value : null;
    }
    /**
     * Validates the typed Payment Core Event ID.
     *
     * @param mixed $value Candidate value.
     */
    public static function event_id_is_valid(mixed $value) : bool
    {
        return \is_string($value) && 1 === \preg_match('/\\Ae[a-z0-9]{20}v\\z/D', $value);
    }
}

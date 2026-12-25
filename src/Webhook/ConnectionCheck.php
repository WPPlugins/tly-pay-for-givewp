<?php

/**
 * Answer to TLY Pay's signed connection check.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Webhook;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
/**
 * TLY Pay sends one signed `endpoint.ping` to this site's notification URL when a connection is
 * established. The site answers with its facts and an acknowledgment signed with the Secret that
 * verified the request, which proves that this plugin, not a cache or a security page, answered.
 * Nothing is stored and the Event Inbox is not touched.
 */
final class ConnectionCheck
{
    public const EVENT_TYPE = 'endpoint.ping';
    public const ACK_HEADER = 'X-TLY-Webhook-Ack';
    public const PLATFORM = 'givewp';
    private const ENVELOPE = array('schema_version', 'event_id', 'event_type', 'occurred_at', 'data');
    /**
     * Validates a signed `endpoint.ping` envelope and returns the endpoint it names.
     *
     * @param string $raw      Exact request body.
     * @param string $event_id Event ID from the signed request headers.
     * @throws Error When the envelope is malformed or names another event.
     */
    public static function endpoint(string $raw, string $event_id) : string
    {
        $event = \json_decode($raw, \true);
        if (!\is_array($event) || !Client::has_fields($event, self::ENVELOPE)) {
            throw new Error('invalid_webhook_envelope', \false);
        }
        if ('1' !== $event['schema_version'] || self::EVENT_TYPE !== $event['event_type'] || !Client::timestamp_is_valid_value($event['occurred_at']) || !\is_array($event['data']) || !\is_string($event['data']['webhook_endpoint_id'] ?? null)) {
            throw new Error('invalid_webhook_envelope', \false);
        }
        if ($event_id !== $event['event_id']) {
            throw new Error('webhook_identity_mismatch', \false);
        }
        return $event['data']['webhook_endpoint_id'];
    }
    /**
     * Returns the exact answer body for the current installation.
     *
     * @param string $event_id Checked Event ID.
     */
    public static function answer(string $event_id) : string
    {
        return self::body($event_id, (string) TLYPAY_GIVEWP_VERSION, \defined('GIVE_VERSION') ? (string) GIVE_VERSION : '', self::gateway_enabled());
    }
    /**
     * Encodes the answer: `{"event_id","platform","plugin_version","platform_version","gateway_enabled"}`.
     *
     * @param string $event_id         Checked Event ID.
     * @param string $plugin_version   This plugin's version.
     * @param string $platform_version GiveWP version.
     * @param bool   $gateway_enabled  Whether the payment method switch is on.
     */
    public static function body(string $event_id, string $plugin_version, string $platform_version, bool $gateway_enabled) : string
    {
        return (string) wp_json_encode(array('event_id' => $event_id, 'platform' => self::PLATFORM, 'plugin_version' => $plugin_version, 'platform_version' => $platform_version, 'gateway_enabled' => $gateway_enabled));
    }
    /**
     * Signs the answer: `v1=` and the lowercase hex HMAC-SHA256 over
     * `<request timestamp>.<event id>.<exact answer body>`, keyed with the Secret that verified the request.
     *
     * @param string $secret    Secret that verified the request.
     * @param string $timestamp Request timestamp header, as received.
     * @param string $event_id  Checked Event ID.
     * @param string $body      Exact answer body.
     */
    public static function ack(string $secret, string $timestamp, string $event_id, string $body) : string
    {
        return 'v1=' . \hash_hmac('sha256', $timestamp . '.' . $event_id . '.' . $body, $secret);
    }
    /** Read GiveWP's saved gateway switch independently of wallet readiness. */
    private static function gateway_enabled() : bool
    {
        $enabled = give_get_option('gateways', array());
        $visual = give_get_option('gateways_v3', array());
        return !empty($enabled['tlypay_givewp']) || !empty($visual['tlypay_givewp']);
    }
}

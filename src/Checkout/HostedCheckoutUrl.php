<?php

/**
 * Frozen Hosted Checkout URL contract.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Config\Release;
/** Builds the exact `<hosted checkout origin>/#payment_id=<id>` URL with the packaged Origin. */
final class HostedCheckoutUrl
{
    /**
     * Builds the exact Hosted Checkout URL.
     *
     * @param string $payment_id Public Payment ID.
     * @throws Error When the installation is incomplete or the Payment ID is invalid.
     */
    public static function build(string $payment_id) : string
    {
        $origin = Release::hosted_checkout_origin();
        if ('' === $origin) {
            throw new Error('connection_unavailable', \false);
        }
        if (!Client::payment_id_is_valid($payment_id)) {
            throw new Error('invalid_payment_id', \false);
        }
        return $origin . '/#payment_id=' . \rawurlencode($payment_id);
    }
    /**
     * Validates the exact Hosted Checkout URL for one Payment ID.
     *
     * @param string $url         Candidate URL.
     * @param string $payment_id Expected Payment ID.
     */
    public static function is_valid(string $url, string $payment_id) : bool
    {
        $origin = Release::hosted_checkout_origin();
        if ('' === $origin || !Client::payment_id_is_valid($payment_id)) {
            return \false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure validator must not depend on WordPress runtime functions.
        $parts = \parse_url($url);
        return \is_array($parts) && 'https' === ($parts['scheme'] ?? null) && \substr($origin, \strlen('https://')) === ($parts['host'] ?? null) && '/' === ($parts['path'] ?? null) && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']) && !isset($parts['query']) && 'payment_id=' . \rawurlencode($payment_id) === ($parts['fragment'] ?? null) && self::build($payment_id) === $url;
    }
}

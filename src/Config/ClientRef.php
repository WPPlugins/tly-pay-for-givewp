<?php

/**
 * Installation-scoped client reference sent with every created Payment.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Config;

use TlyPay\GiveWp\Api\Error;
/**
 * Persists the reference independently of the connection so Disconnect and reconnect keep it.
 */
final class ClientRef
{
    public const OPTION = 'tlypay_givewp_client_ref';
    private const PREFIX = 'gv_';
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';
    private const RANDOM_LEN = 20;
    /** Returns the stored reference, or an empty string before the first Payment. */
    public static function stored() : string
    {
        $value = get_option(self::OPTION, '');
        return self::is_valid($value) ? $value : '';
    }
    /**
     * Returns the stored reference, generating it once from a CSPRNG when first needed.
     *
     * The first value is written with an insert that never replaces an existing row (add_option()
     * would overwrite a concurrent winner), and the persisted value is read back from the database,
     * so concurrent first Payments send the same reference.
     *
     * @throws Error When the stored value is corrupt or cannot be persisted.
     */
    public static function ensure() : string
    {
        global $wpdb;
        $value = get_option(self::OPTION, \false);
        if (\false === $value) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic first write; the Options API has no insert-if-absent.
            $saved = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, self::OPTION, self::generate()));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The winner of the insert must be read past the option caches.
            $value = \false === $saved ? \false : $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION));
            wp_cache_delete('notoptions', 'options');
            wp_cache_delete(self::OPTION, 'options');
        }
        if (!self::is_valid($value)) {
            throw new Error('client_ref_unavailable', \false);
        }
        return $value;
    }
    /**
     * Validates the platform-coded reference shape.
     *
     * @param mixed $value Candidate value.
     * @phpstan-assert-if-true string $value
     */
    public static function is_valid(mixed $value) : bool
    {
        return \is_string($value) && 1 === \preg_match('/\\Agv_[0-9a-z]{20}\\z/D', $value);
    }
    /** Draws the random part uniformly from the allowed alphabet. */
    private static function generate() : string
    {
        $value = self::PREFIX;
        $max = \strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::RANDOM_LEN; ++$i) {
            $value .= self::ALPHABET[\random_int(0, $max)];
        }
        return $value;
    }
}

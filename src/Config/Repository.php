<?php

/**
 * Protected WordPress option persistence for the active connection.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Config;

/**
 * Stores the active connection in one non-autoloaded server-side option.
 */
final class Repository
{
    public const OPTION = 'tlypay_givewp_settings_v1';
    /**
     * Reads the normalized active connection.
     *
     * @return array<string, mixed>
     */
    public function get() : array
    {
        $value = get_option(self::OPTION, array());
        return \TlyPay\GiveWp\Config\Connection::normalize($value);
    }
    /**
     * Persists the active connection with autoload disabled.
     *
     * @param array<string, mixed> $connection Connection settings.
     */
    public function save(array $connection) : bool
    {
        $normalized = \TlyPay\GiveWp\Config\Connection::normalize($connection);
        $stored = get_option(self::OPTION, \false);
        if (\false === $stored) {
            return add_option(self::OPTION, $normalized, '', \false);
        }
        if ($stored === $normalized) {
            return \true;
        }
        return update_option(self::OPTION, $normalized, \false);
    }
    /**
     * Replaces the stored connection only while the database still holds the expected one.
     *
     * A connection check reads the connection, calls TLY Pay and writes back its result; meanwhile
     * another request may save new credentials, and this request's option cache still shows the old
     * ones. The stored value is therefore read past the cache and replaced by one conditional
     * update, so a stale check can never write the previous credentials back.
     *
     * @param array<string, mixed> $expected Connection the caller read before its work.
     * @param array<string, mixed> $next     Connection to store.
     * @return bool Whether the stored connection is now `$next`; false when another request changed it.
     * @throws ValidationError With the retryable `persistence_failed` when the database read or write fails.
     */
    public function replace(array $expected, array $next) : bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The comparison must see the committed value, not the option cache.
        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION));
        if ('' !== $wpdb->last_error) {
            throw new \TlyPay\GiveWp\Config\ValidationError('persistence_failed', \true);
        }
        if (!\is_string($raw) || \TlyPay\GiveWp\Config\Connection::normalize(maybe_unserialize($raw)) !== \TlyPay\GiveWp\Config\Connection::normalize($expected)) {
            return \false;
        }
        $value = maybe_serialize(\TlyPay\GiveWp\Config\Connection::normalize($next));
        if ($value !== $raw) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compare-and-swap on the exact stored bytes.
            $saved = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, self::OPTION, $raw));
            wp_cache_delete(self::OPTION, 'options');
            if (\false === $saved) {
                throw new \TlyPay\GiveWp\Config\ValidationError('persistence_failed', \true);
            }
            if (1 !== $saved) {
                return \false;
            }
        }
        return \true;
    }
    /**
     * Removes the stored connection; a missing option already satisfies the request.
     */
    public function delete() : bool
    {
        if (\false === get_option(self::OPTION, \false)) {
            return \true;
        }
        return delete_option(self::OPTION);
    }
    /**
     * Returns the only active connection.
     *
     * @return array<string, mixed>
     */
    public function connection() : array
    {
        return $this->get();
    }
}

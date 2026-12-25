<?php

/**
 * Public release constants packaged as connection-config.php.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Config;

/**
 * The single runtime validation of the generated `connection-config.php`, whose ranges
 * `tools/write-connection-config.mjs` mirrors. A missing or invalid file is an incomplete
 * installation: checkout and new connections stay unavailable.
 */
final class Release
{
    public const MIN_RECOVERY_DELAY_SECS = 30;
    public const MAX_RECOVERY_DELAY_SECS = 86400;
    public const MIN_WIDGET_TIMEOUT_SECS = 5;
    public const MAX_WIDGET_TIMEOUT_SECS = 120;
    private const WIDGET_SCRIPT_PATH = '/widget/crypto-pay.js';
    /**
     * Validated values of the current release file.
     *
     * @var array{api_origin: string, console_origin: string, connection_ttl_secs: int, payment_recovery_delay_secs: int, widget_origin: string, widget_action_timeout_secs: int, test_api_origin: string, test_console_origin: string, test_widget_origin: string}|null
     */
    private static ?array $values = null;
    /**
     * Makes a generated release file current; the plugin loads its packaged file, tests a fixture.
     *
     * @param string $file Path of the generated `connection-config.php`.
     */
    public static function load(string $file) : void
    {
        $config = \is_readable($file) ? require $file : null;
        self::$values = \is_array($config) && self::valid($config) ? array('api_origin' => $config['api_origin'], 'console_origin' => $config['console_origin'], 'connection_ttl_secs' => $config['connection_ttl_secs'], 'payment_recovery_delay_secs' => $config['payment_recovery_delay_secs'], 'widget_origin' => $config['widget_origin'], 'widget_action_timeout_secs' => $config['widget_action_timeout_secs'], 'test_api_origin' => $config['test_api_origin'], 'test_console_origin' => $config['test_console_origin'], 'test_widget_origin' => $config['test_widget_origin']) : null;
    }
    /** True when the release file was present and valid. */
    public static function complete() : bool
    {
        return null !== self::$values;
    }
    /** The Public API Origin of the server-side requests, or '' for an incomplete installation. */
    public static function api_origin() : string
    {
        return \TlyPay\GiveWp\Config\Target::api_origin();
    }
    /** The registered TLY Pay app Origin, or '' for an incomplete installation. */
    public static function console_origin() : string
    {
        return \TlyPay\GiveWp\Config\Target::console_origin();
    }
    /** The authorization TTL in seconds, or 0 for an incomplete installation. */
    public static function connection_ttl_secs() : int
    {
        return self::$values['connection_ttl_secs'] ?? 0;
    }
    /** Age of a `creating` intent before the scheduled replay, or 0 for an incomplete installation. */
    public static function payment_recovery_delay_secs() : int
    {
        return self::$values['payment_recovery_delay_secs'] ?? 0;
    }
    /**
     * The Hosted Checkout page Origin, or '' for an incomplete installation. The Hosted page and
     * the Widget script are served from the same Checkout Origin, so one release constant covers both.
     */
    public static function hosted_checkout_origin() : string
    {
        return \TlyPay\GiveWp\Config\Target::widget_origin();
    }
    /**
     * Packaged origins of the standard or the test site, empty for an incomplete installation.
     *
     * @param bool $test Whether the test site origins are wanted.
     * @return array{api_origin: string, console_origin: string, widget_origin: string}
     */
    public static function site_origins(bool $test) : array
    {
        $prefix = $test ? 'test_' : '';
        return array('api_origin' => self::$values[$prefix . 'api_origin'] ?? '', 'console_origin' => self::$values[$prefix . 'console_origin'] ?? '', 'widget_origin' => self::$values[$prefix . 'widget_origin'] ?? '');
    }
    /** The fixed Checkout Widget script URL, or '' for an incomplete installation. */
    public static function widget_script_url() : string
    {
        $origin = self::hosted_checkout_origin();
        return '' === $origin ? '' : $origin . self::WIDGET_SCRIPT_PATH;
    }
    /** Deadline for loading or opening the Widget in seconds, or 0 for an incomplete installation. */
    public static function widget_action_timeout_secs() : int
    {
        return self::$values['widget_action_timeout_secs'] ?? 0;
    }
    /**
     * Checks every release constant of a generated file.
     *
     * @param array<mixed> $config Generated file contents.
     */
    private static function valid(array $config) : bool
    {
        $ttl = $config['connection_ttl_secs'] ?? null;
        $delay = $config['payment_recovery_delay_secs'] ?? null;
        $timeout = $config['widget_action_timeout_secs'] ?? null;
        foreach (array('api_origin', 'console_origin', 'widget_origin', 'test_api_origin', 'test_console_origin', 'test_widget_origin') as $key) {
            if (!self::origin($config[$key] ?? null)) {
                return \false;
            }
        }
        return \is_int($ttl) && $ttl > 0 && \is_int($delay) && $delay >= self::MIN_RECOVERY_DELAY_SECS && $delay <= self::MAX_RECOVERY_DELAY_SECS && \is_int($timeout) && $timeout >= self::MIN_WIDGET_TIMEOUT_SECS && $timeout <= self::MAX_WIDGET_TIMEOUT_SECS;
    }
    /**
     * Whether a value is an HTTPS origin without credentials, path, query or fragment.
     *
     * @param mixed $value Candidate origin.
     */
    private static function origin(mixed $value) : bool
    {
        return \is_string($value) && 1 === \preg_match('#\\Ahttps://[^/?\\#\\s@]+\\z#D', $value);
    }
}

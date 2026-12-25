<?php

/**
 * Effective TLY Pay site for this installation.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Config;

/**
 * Resolves the standard site or the packaged test site. Both come from connection-config.php;
 * the source contains no site hostnames.
 */
final class Target
{
    public const OPTION = 'tlypay_givewp_target';
    public const MODE_STANDARD = 'standard';
    public const MODE_TEST = 'test';
    /** Stored mode, or standard when the option is missing or unknown. */
    public static function mode() : string
    {
        $mode = self::stored_mode();
        return \in_array($mode, array(self::MODE_STANDARD, self::MODE_TEST), \true) ? $mode : self::MODE_STANDARD;
    }
    /** API origin used for server-side requests. */
    public static function api_origin() : string
    {
        return self::origins()['api_origin'];
    }
    /** App origin used for connect and account links. */
    public static function console_origin() : string
    {
        return self::origins()['console_origin'];
    }
    /** Checkout origin used for the hosted page and the widget script. */
    public static function widget_origin() : string
    {
        return self::origins()['widget_origin'];
    }
    /**
     * Origins currently in effect.
     *
     * @return array{api_origin: string, console_origin: string, widget_origin: string}
     */
    public static function origins() : array
    {
        return \TlyPay\GiveWp\Config\Release::site_origins(self::MODE_TEST === self::mode());
    }
    /**
     * Mode shown on the advanced form.
     *
     * @return array{mode: string}
     */
    public static function form() : array
    {
        return array('mode' => self::mode());
    }
    /**
     * Saves Standard or Test. Any other mode is rejected.
     *
     * @param string $mode standard or test.
     */
    public static function save(string $mode) : bool
    {
        if (!\in_array($mode, array(self::MODE_STANDARD, self::MODE_TEST), \true)) {
            return \false;
        }
        update_option(self::OPTION, array('mode' => $mode), \false);
        return \true;
    }
    /** Reads the stored mode without trusting the option shape. */
    private static function stored_mode() : string
    {
        if (!\function_exists('get_option')) {
            return self::MODE_STANDARD;
        }
        $value = get_option(self::OPTION, array());
        return \is_array($value) && \is_string($value['mode'] ?? null) ? $value['mode'] : self::MODE_STANDARD;
    }
}

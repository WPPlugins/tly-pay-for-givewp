<?php

/**
 * Plugin Name: TLY Pay for GiveWP
 * Plugin URI: https://tlypay.com/integrations/givewp/
 * Description: Accept one-time crypto donations in GiveWP, paid straight to your own wallet.
 * Version: 1.0.3
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Requires Plugins: give
 * Author: TLY Pay
 * Author URI: https://tlypay.com/
 * Text Domain: tly-pay-for-givewp
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace {
    \defined('ABSPATH') || exit;
    if (\defined('TLYPAY_GIVEWP_FILE')) {
        return;
    }
    \define('TLYPAY_GIVEWP_FILE', __FILE__);
    \define('TLYPAY_GIVEWP_VERSION', '1.0.3');
    $tlypay_givewp_autoload = __DIR__ . '/vendor/autoload.php';
    if (!\is_readable($tlypay_givewp_autoload)) {
        \add_action('admin_notices', static function () : void {
            if (!\current_user_can('activate_plugins')) {
                return;
            }
            echo '<div class="notice notice-error"><p>';
            echo \esc_html__('TLY Pay for GiveWP is missing its vendor directory. Install the release ZIP instead of the source tree.', 'tly-pay-for-givewp');
            echo '</p></div>';
        });
        return;
    }
    require_once $tlypay_givewp_autoload;
    \TlyPay\GiveWp\Config\Release::load(__DIR__ . '/connection-config.php');
    \add_action('plugins_loaded', array(\TlyPay\GiveWp\Plugin::class, 'boot'));
    \register_deactivation_hook(__FILE__, array(\TlyPay\GiveWp\Plugin::class, 'deactivate'));
}

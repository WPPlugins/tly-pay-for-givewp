<?php

/**
 * Connects the standalone adapter to WordPress and GiveWP.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp;

use TlyPay\GiveWp\Admin\OrderReconcile;
use TlyPay\GiveWp\Admin\Settings;
use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Checkout\ActionProcessor;
use TlyPay\GiveWp\Checkout\Gateway;
use TlyPay\GiveWp\Checkout\PaymentRepository;
use TlyPay\GiveWp\Config\Repository;
use TlyPay\GiveWp\Config\Service;
use TlyPay\GiveWp\Webhook\Controller;
use TlyPay\GiveWp\Webhook\Processor;
/** WordPress entry points. */
final class Plugin
{
    /**
     * First release to sign custom gateway route arguments; readme.txt, README.md and
     * the release manifest state the same value (PluginBootTest checks them).
     */
    public const MIN_GIVEWP_VERSION = '4.16.8';
    /**
     * Whether a GiveWP version is supported: the verified minimum or a later 4.x.
     *
     * @param string $version Installed `GIVE_VERSION`.
     */
    public static function supports_givewp(string $version) : bool
    {
        return \version_compare($version, self::MIN_GIVEWP_VERSION, '>=') && \version_compare($version, '5.0', '<');
    }
    /**
     * Register after GiveWP has loaded.
     *
     * The order listeners are added here, on `plugins_loaded`, not on `init`: GiveWP handles the order
     * details form in its own `init` callback, added before this plugin loads, and redirects right
     * after changing the status, so a listener added on `init` would miss that change.
     */
    public static function boot() : void
    {
        if (is_multisite()) {
            add_action('admin_notices', static function () : void {
                if (!current_user_can('activate_plugins')) {
                    return;
                }
                echo '<div class="notice notice-error"><p>' . esc_html__('TLY Pay requires a single-site WordPress installation.', 'tly-pay-for-givewp') . '</p></div>';
            });
            return;
        }
        if (!\defined('GIVE_VERSION') || !self::supports_givewp((string) GIVE_VERSION)) {
            add_action('admin_notices', static function () : void {
                if (!current_user_can('activate_plugins')) {
                    return;
                }
                /* translators: %s: lowest supported GiveWP version, for example 4.16.8. */
                echo '<div class="notice notice-error"><p>' . esc_html(\sprintf(__('TLY Pay requires GiveWP %s or a later 4.x release.', 'tly-pay-for-givewp'), self::MIN_GIVEWP_VERSION)) . '</p></div>';
            });
            return;
        }
        Gateway::register();
        (new ActionProcessor())->register();
        add_action('init', array(self::class, 'initialize'));
    }
    /** Register workers, order administration, and the buyer's payment window. */
    public static function initialize() : void
    {
        global $wpdb;
        $repository = new Repository();
        $service = new Service($repository, new Client());
        $service->register_health_check();
        if (is_admin()) {
            (new Settings($repository, $service))->register();
            (new OrderReconcile(new PaymentRepository($wpdb)))->register();
        }
        add_action('rest_api_init', array(new Controller(), 'register'));
        (new Processor())->register();
    }
    /** Keep order history and preferences when deactivated. */
    public static function deactivate() : void
    {
        Service::stop_health_check();
        foreach (array(ActionProcessor::CANCEL_HOOK, ActionProcessor::RECOVERY_HOOK, ActionProcessor::RECONCILE_HOOK, ActionProcessor::REPAIR_HOOK, Processor::PRUNE_HOOK, Processor::RECOVERY_HOOK, Processor::SWEEP_HOOK, Controller::ACTION_HOOK) as $hook) {
            wp_unschedule_hook($hook);
        }
    }
}

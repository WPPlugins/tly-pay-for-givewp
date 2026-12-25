<?php

/**
 * Remove the gateway's private data on permanent deletion.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace {
    \defined('WP_UNINSTALL_PLUGIN') || exit;
    (static function () : void {
        global $wpdb;
        require_once __DIR__ . '/vendor/autoload.php';
        \TlyPay\GiveWp\Plugin::deactivate();
        foreach (array(\TlyPay\GiveWp\Config\Repository::OPTION, \TlyPay\GiveWp\Config\Target::OPTION, \TlyPay\GiveWp\Webhook\EventInbox::SCHEMA_OPTION) as $option) {
            \delete_option($option);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Delete only transients belonging to this uninstalled gateway.
        $pending = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('_transient_tlypay_givewp_connect_') . '%'));
        foreach ($pending as $name) {
            \delete_transient(\substr($name, \strlen('_transient_')));
        }
        $settings = \get_option('give_settings', array());
        if (\is_array($settings)) {
            unset($settings['gateways']['tlypay_givewp'], $settings['gateways_v3']['tlypay_givewp'], $settings['gateways_label']['tlypay_givewp'], $settings['gateways_label_v3']['tlypay_givewp'], $settings['tlypay_givewp_mode'], $settings['tlypay_givewp_title'], $settings['tlypay_givewp_marks'], $settings['tlypay_givewp_names']);
            foreach (array('default_gateway', 'default_gateway_v3') as $key) {
                if ('tlypay_givewp' === ($settings[$key] ?? '')) {
                    unset($settings[$key]);
                }
            }
            \update_option('give_settings', $settings);
        }
        // Existing sales keep their Payment references, creation keys and installation reference.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only remove the uninstalled plugin's notification inbox.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'tlypay_givewp_webhook_event'));
    })();
}

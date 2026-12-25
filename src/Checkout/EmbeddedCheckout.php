<?php

/**
 * Same-site payment window for a pending GiveWP order.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use TlyPay\GiveWp\Config\Release;
use TlyPay\GiveWp\Config\Repository;
/** Launch from the donor's signed continuation URL, including after a reload or unpaid close. */
final class EmbeddedCheckout
{
    /**
     * Serve the authenticated GiveWP gateway continuation.
     *
     * @param int $id Donation id covered by GiveWP's gateway route signature.
     */
    public function launch(int $id) : void
    {
        global $wpdb;
        nocache_headers();
        $order = \Give\Donations\Models\Donation::find($id);
        $row = (new \TlyPay\GiveWp\Checkout\PaymentRepository($wpdb))->find_by_order($id);
        $connection = (new Repository())->get();
        $key = \Give_Session::get_instance()->get('tlypay_givewp_window_' . $id);
        if (!$order || !\is_string($key) || '' === $key || !\hash_equals($order->purchaseKey, $key) || \TlyPay\GiveWp\Checkout\Gateway::ID !== $order->gatewayId || !$row || !\is_string($row['payment_id'] ?? null) || !\TlyPay\GiveWp\Checkout\CreationService::embedded_intent($row) || '' === $connection['api_key'] || $connection['store_ref'] !== $row['store_ref']) {
            wp_die(esc_html__('Open this payment from the checkout page.', 'tly-pay-for-givewp'), '', array('response' => 403));
        }
        $hosted = \TlyPay\GiveWp\Checkout\HostedCheckoutUrl::build((string) $row['payment_id']);
        $body = \json_decode($row['request_json'], \true);
        $config = array('opening' => __('Opening payment window...', 'tly-pay-for-givewp'), 'scriptUrl' => Release::widget_script_url(), 'timeoutMs' => Release::widget_action_timeout_secs() * 1000, 'paidStatuses' => array('paid', 'overpaid'), 'returnUrl' => $body['return_url']);
        wp_enqueue_script('tlypay-givewp-embedded', plugins_url('build/checkout-embedded.js', TLYPAY_GIVEWP_FILE), array(), TLYPAY_GIVEWP_VERSION, \true);
        wp_add_inline_script('tlypay-givewp-embedded', 'window.tlypayGiveWpEmbedded = ' . wp_json_encode($config, \JSON_HEX_TAG) . ';', 'before');
        \header('Referrer-Policy: no-referrer');
        \header('X-Robots-Tag: noindex, nofollow');
        ?>
		<!doctype html><html <?php 
        language_attributes();
        ?>><head><meta charset="<?php 
        bloginfo('charset');
        ?>"><meta name="viewport" content="width=device-width,initial-scale=1">
		<title><?php 
        esc_html_e('Complete your donation', 'tly-pay-for-givewp');
        ?></title><?php 
        wp_head();
        ?></head>
		<body><main><h1><?php 
        esc_html_e('Complete your donation', 'tly-pay-for-givewp');
        ?></h1>
		<button type="button" id="tlypay-givewp-open" hidden><?php 
        esc_html_e('Open payment window', 'tly-pay-for-givewp');
        ?></button>
		<a id="tlypay-givewp-hosted" href="<?php 
        echo esc_url($hosted);
        ?>"><?php 
        esc_html_e('Continue on TLY Pay', 'tly-pay-for-givewp');
        ?></a>
		</main><?php 
        wp_footer();
        ?></body></html>
		<?php 
        exit;
    }
}

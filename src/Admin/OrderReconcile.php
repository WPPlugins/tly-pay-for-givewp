<?php

/**
 * Reconcile action on the GiveWP order details page.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Admin;

use TlyPay\GiveWp\Checkout\ActionProcessor;
use TlyPay\GiveWp\Checkout\Gateway;
use TlyPay\GiveWp\Checkout\PaymentRepository;
/**
 * Lets an administrator who may edit the order ask the shared synchronizer for its latest status.
 */
final class OrderReconcile
{
    public const ACTION = 'tlypay_givewp_reconcile_order';
    /**
     * Binds the Payment associations and the background action coordinator.
     *
     * @param PaymentRepository    $payments Durable Payment associations.
     * @param ActionProcessor|null $actions  Background action coordinator.
     */
    public function __construct(private readonly PaymentRepository $payments, private readonly ?ActionProcessor $actions = null)
    {
    }
    /** Registers the order details button and its request handler. */
    public function register() : void
    {
        add_action('give_view_donation_details_payment_meta_after', array($this, 'render'));
        add_action('admin_notices', array($this, 'modern_details'));
        add_action('admin_post_' . self::ACTION, array($this, 'reconcile'));
    }
    /** Display the action above GiveWP's modern donation details application. */
    public function modern_details() : void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin screen selection.
        if ('give_forms_page_give-payment-history' === get_current_screen()?->id && isset($_GET['id']) && 'view-payment-details' !== sanitize_key(wp_unslash($_GET['view'] ?? ''))) {
            $this->render(absint($_GET['id']));
        }
        // phpcs:enable
    }
    /**
     * Shows the Reconcile button, and the outcome of the last request, on donation details.
     *
     * @param int $order_id GiveWP order ID.
     */
    public function render(int $order_id) : void
    {
        $payment_id = $this->payment_id($order_id);
        if ('' === $payment_id) {
            return;
        }
        $url = add_query_arg(array('action' => self::ACTION, 'order' => $order_id, '_wpnonce' => wp_create_nonce(self::nonce_action($order_id))), admin_url('admin-post.php'));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only feedback of the request that redirected here.
        $result = sanitize_key(wp_unslash($_GET['tly_result'] ?? ''));
        $messages = array('reconcile_scheduled' => __('Payment status check requested. The donation will update once the latest status is received.', 'tly-pay-for-givewp'), 'reconcile_unavailable' => __('This donation has no TLY Pay payment to reconcile yet.', 'tly-pay-for-givewp'), 'reconcile_failed' => __('Could not start the payment status check. Try again in a few minutes.', 'tly-pay-for-givewp'));
        echo '<div class="notice notice-info inline"><p>TLY Pay &middot; <code>' . esc_html($payment_id) . '</code> <a class="button button-secondary" href="' . esc_url($url) . '">' . esc_html__('Reconcile', 'tly-pay-for-givewp') . '</a></p></div>';
        if (isset($messages[$result])) {
            echo '<div class="notice inline"><p>' . esc_html($messages[$result]) . '</p></div>';
        }
    }
    /** Schedules one reconciliation after an explicit, nonce-checked administrator request. */
    public function reconcile() : void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce names this order and is checked below.
        $order_id = absint(wp_unslash($_GET['order'] ?? 0));
        if ($order_id <= 0 || !current_user_can('edit_give_payments', $order_id)) {
            wp_die(esc_html__('You are not allowed to reconcile TLY Pay donations.', 'tly-pay-for-givewp'), '', array('response' => 403));
        }
        check_admin_referer(self::nonce_action($order_id));
        try {
            $row = $this->payments->find_by_order($order_id);
        } catch (\Throwable) {
            $this->finish($order_id, 'reconcile_failed');
        }
        if (null === $row || !\is_string($row['payment_id'] ?? null)) {
            $this->finish($order_id, 'reconcile_unavailable');
        }
        try {
            ($this->actions ?? new ActionProcessor(null, $this->payments))->schedule_reconcile($order_id);
        } catch (\Throwable) {
            $this->finish($order_id, 'reconcile_failed');
        }
        $this->finish($order_id, 'reconcile_scheduled');
    }
    /**
     * Whether the order was paid with TLY Pay, has a Payment and may be edited by this user.
     *
     * @param int $order_id GiveWP order ID.
     */
    private function payment_id(int $order_id) : string
    {
        $order = \Give\Donations\Models\Donation::find($order_id);
        if (!$order || Gateway::ID !== $order->gatewayId || !current_user_can('edit_give_payments', $order_id)) {
            return '';
        }
        try {
            $row = $this->payments->find_by_order($order_id);
        } catch (\Throwable) {
            return '';
        }
        return (string) ($row['payment_id'] ?? '');
    }
    /**
     * Returns to the order details page with a feedback code.
     *
     * @param int    $order_id GiveWP order ID.
     * @param string $result   Feedback code.
     */
    private function finish(int $order_id, string $result) : never
    {
        wp_safe_redirect(add_query_arg('tly_result', $result, self::order_url($order_id)));
        exit;
    }
    /**
     * GiveWP order details page of one order.
     *
     * @param int $order_id GiveWP order ID.
     */
    public static function order_url(int $order_id) : string
    {
        return add_query_arg('id', $order_id, admin_url('edit.php?post_type=give_forms&page=give-payment-history'));
    }
    /**
     * Nonce action bound to one order.
     *
     * @param int $order_id GiveWP order ID.
     */
    private static function nonce_action(int $order_id) : string
    {
        return self::ACTION . '_' . $order_id;
    }
}

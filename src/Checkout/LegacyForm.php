<?php

/**
 * One-time payment availability in GiveWP option-based forms.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

/** Use the same price-level and donor-choice rules as GiveWP's legacy adapter. */
final class LegacyForm
{
    /**
     * GiveWP omits the form ID from both choice filters. Read it from the active
     * native getter so adjacent forms, nested renders and AJAX share no state.
     *
     * @param string|null $choice GiveWP's selection.
     * @param int|null    $version Form generation of the default gateway.
     */
    public static function available_choice(?string $choice, ?int $version = 2) : ?string
    {
        if (2 !== $version) {
            return $choice;
        }
        // Only the public getter's first argument is used. WordPress dispatches through WP_Hook.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace,PHPCompatibility.FunctionUse.ArgumentFunctionsReportCurrentValue.NeedsInspection -- The active GiveWP getter's current form ID is required.
        foreach (\debug_backtrace(0, 6) as $frame) {
            if (!\in_array($frame['function'], array('give_get_chosen_gateway', 'give_get_default_gateway'), \true)) {
                continue;
            }
            $form_id = (int) ($frame['args'][0] ?? 0);
            if ($form_id) {
                $enabled = give_get_enabled_payment_gateways($form_id, 2);
                if (!isset($enabled[$choice])) {
                    foreach (array(give_get_meta($form_id, '_give_default_gateway', \true), give_get_option('default_gateway')) as $default) {
                        if (\is_string($default) && isset($enabled[$default])) {
                            return $default;
                        }
                    }
                    return (string) \array_key_first($enabled);
                }
            }
            break;
        }
        return $choice;
    }
    /**
     * Payment choices available for each price, including a custom donation.
     *
     * @param int $form_id Form ID.
     * @return array<int|string,bool>
     */
    private static function levels(int $form_id) : array
    {
        $ids = give_has_variable_prices($form_id) ? give_get_variable_price_ids($form_id) : array('0');
        if (give_is_setting_enabled(give_get_meta($form_id, '_give_custom_amount', \true))) {
            $ids[] = 'custom';
        }
        $result = array();
        foreach ($ids as $id) {
            $result[$id] = give_recurring_is_donation_recurring(array('post_data' => array('give-form-id' => $form_id, 'give-price-id' => $id)));
        }
        return $result;
    }
    /**
     * Hide the gateway entirely when every price requires a subscription.
     *
     * @param int $form_id Form ID.
     */
    public static function recurring_only(int $form_id) : bool
    {
        return 'yes_admin' === give_get_meta($form_id, '_give_recurring', \true) && !\in_array(\false, self::levels($form_id), \true);
    }
    /**
     * Let the legacy form update its radio buttons as the donor changes terms.
     *
     * @param int $form_id Form ID.
     */
    public static function render(int $form_id) : void
    {
        $choice = give_get_meta($form_id, '_give_recurring', \true);
        if (!isset(give_get_enabled_payment_gateways($form_id, 2)[\TlyPay\GiveWp\Checkout\Gateway::ID])) {
            return;
        }
        wp_enqueue_script('tlypay-givewp-legacy-form', plugins_url('build/legacy-form.js', TLYPAY_GIVEWP_FILE), array(), TLYPAY_GIVEWP_VERSION, \true);
        \TlyPay\GiveWp\Checkout\Gateway::preload('tlypay-givewp-legacy-form');
        if (!\in_array($choice, array('yes_admin', 'yes_donor'), \true)) {
            return;
        }
        echo '<span hidden data-tlypay-givewp-levels="' . esc_attr((string) wp_json_encode((object) self::levels($form_id))) . '"></span>';
    }
    /**
     * Refuse a forged legacy selection before GiveWP creates a subscription.
     *
     * @param mixed               $validated GiveWP validation result.
     * @param array<string,mixed> $posted Data supplied by the GiveWP validation action.
     */
    public static function validate(mixed $validated, array $posted) : void
    {
        if (($validated['gateway'] ?? null) === \TlyPay\GiveWp\Checkout\Gateway::ID && !empty($posted['give-form-id']) && give_recurring_is_donation_recurring(array('post_data' => $posted))) {
            give_set_error('tlypay_givewp_recurring', __('Choose another payment method for recurring donations.', 'tly-pay-for-givewp'));
        }
    }
}

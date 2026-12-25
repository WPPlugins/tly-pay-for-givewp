<?php

/**
 * GiveWP payment method for one-time donations.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use Give\Donations\Models\Donation;
use Give\Framework\FieldsAPI\DonationForm;
use Give\Framework\PaymentGateways\Commands\RedirectOffsite;
use Give\Framework\PaymentGateways\Exceptions\PaymentGatewayException;
use Give\Framework\PaymentGateways\PaymentGateway;
use Give\Framework\PaymentGateways\PaymentGatewayRegister;
use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error;
use TlyPay\GiveWp\Config\Release;
use TlyPay\GiveWp\Config\Repository;
use TlyPay\GiveWp\Config\Service;
use TlyPay\GiveWp\Config\Target;
/** Both GiveWP form generations submit the persisted donation through createPayment. */
final class Gateway extends PaymentGateway
{
    public const ID = 'tlypay_givewp';
    /**
     * GiveWP authenticates these methods before dispatch.
     *
     * @var string[]
     */
    public $secureRouteMethods = array('openWindow');
    // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- GiveWP API.
    /** Register both form adapters before GiveWP constructs its gateway registry. */
    public static function register() : void
    {
        add_action('givewp_register_payment_gateway', static fn(PaymentGatewayRegister $registry) => $registry->registerGateway(self::class));
        add_filter('give_enabled_payment_gateways', array(self::class, 'available'), 99, 3);
        add_filter('give_default_gateway', array(\TlyPay\GiveWp\Checkout\LegacyForm::class, 'available_choice'), \PHP_INT_MAX, 2);
        add_filter('give_chosen_gateway', array(\TlyPay\GiveWp\Checkout\LegacyForm::class, 'available_choice'), \PHP_INT_MAX);
        add_action('give_payment_mode_top', array(\TlyPay\GiveWp\Checkout\LegacyForm::class, 'render'));
        add_action('give_checkout_error_checks', array(\TlyPay\GiveWp\Checkout\LegacyForm::class, 'validate'), 10, 2);
        add_filter('givewp_donation_form_enabled_gateways', static fn(array $gateways, int $form_id): array => self::available($gateways, $form_id, 3), 99, 2);
        add_action('givewp_donation_form_schema', array(self::class, 'filter_currencies'), \PHP_INT_MAX);
    }
    /**
     * Filter enabled gateways by the form's currency and the connected wallet.
     *
     * @param array<string,mixed> $gateways GiveWP gateways.
     * @param int|null            $form_id Donation form.
     * @param int|null            $version Legacy gateway list generation.
     * @return array<string,mixed>
     */
    public static function available(array $gateways, ?int $form_id = null, ?int $version = null) : array
    {
        if (!isset($gateways[self::ID])) {
            return $gateways;
        }
        $repository = new Repository();
        $service = new Service($repository, new Client());
        if (!$service->payments_ready() || 3 !== $version && give_get_currency($form_id) !== $repository->get()['primary_source_ref'] || 2 === $version && $form_id && \TlyPay\GiveWp\Checkout\LegacyForm::recurring_only($form_id) || give_is_test_mode() && Target::MODE_TEST !== Target::mode()) {
            unset($gateways[self::ID]);
        }
        return $gateways;
    }
    /**
     * GiveWP's currency switcher filters the gateway list as the donor changes currency.
     *
     * @param DonationForm $form Form schema.
     */
    public static function filter_currencies(DonationForm $form) : void
    {
        $currency = (new Repository())->get()['primary_source_ref'];
        foreach ($form->getCurrencySwitcherSettings() as $setting) {
            if ($setting->getId() !== $currency) {
                $setting->gateways(\array_values(\array_diff($setting->getGateways(), array(self::ID))));
            }
        }
    }
    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName -- Host gateway interface.
    /** GiveWP gateway identifier. */
    public static function id() : string
    {
        return self::ID;
    }
    /** Legacy accessor required by the gateway interface. */
    public function getId() : string
    {
        return self::ID;
    }
    /** Merchant-facing name. */
    public function getName() : string
    {
        return 'TLY Pay';
    }
    /**
     * Refuse a recurring submission even if a caller bypasses form availability.
     *
     * @param Donation                                $donation GiveWP donation.
     * @param \Give\Subscriptions\Models\Subscription $subscription GiveWP subscription.
     * @param array<string,mixed>                     $gatewayData GiveWP gateway context.
     * @throws PaymentGatewayException Always, before any API request.
     */
    public function createSubscription(Donation $donation, \Give\Subscriptions\Models\Subscription $subscription, $gatewayData) : never
    {
        throw new PaymentGatewayException(esc_html__('Choose another payment method for recurring donations.', 'tly-pay-for-givewp'));
    }
    /** Donor-facing name. */
    public function getPaymentMethodLabel() : string
    {
        return __('Crypto payment', 'tly-pay-for-givewp');
    }
    /** Recurring donations must never use a one-time Payment. */
    public function supportsSubscriptions() : bool
    {
        return \false;
    }
    /**
     * Register the visual form builder's donor-side gateway.
     *
     * @param int $formId GiveWP form.
     */
    public function enqueueScript(int $formId) : void
    {
        wp_enqueue_script(self::ID, plugins_url('build/gateway.js', TLYPAY_GIVEWP_FILE), array('givewp-donation-form-registrars', 'wp-element'), TLYPAY_GIVEWP_VERSION, \true);
        self::preload(self::ID);
        self::enqueue_style();
    }
    /**
     * Pass the loader to the donor form only for embedded payments.
     *
     * @param string $handle Form script.
     */
    public static function preload(string $handle) : void
    {
        if ('hosted' !== give_get_option('tlypay_givewp_mode', 'embedded')) {
            wp_add_inline_script($handle, 'window.tlypayGiveWpWidgetUrl = ' . wp_json_encode(Release::widget_script_url(), \JSON_HEX_TAG) . ';', 'before');
        }
    }
    /**
     * Pass the same escaped appearance to the visual form as the legacy form.
     *
     * @param int $formId GiveWP form.
     * @return array{markup:string,currency:string}
     */
    public function formSettings(int $formId) : array
    {
        return array('markup' => $this->getLegacyFormFieldMarkup($formId, array()), 'currency' => (string) (new Repository())->get()['primary_source_ref']);
    }
    /**
     * Render the option-based form's fields.
     *
     * @param int                 $formId GiveWP form.
     * @param array<string,mixed> $args GiveWP field arguments.
     */
    public function getLegacyFormFieldMarkup(int $formId, array $args) : string
    {
        self::enqueue_style();
        \ob_start();
        \TlyPay\GiveWp\Checkout\Appearance::render();
        return (string) \ob_get_clean();
    }
    /** Load appearance rules in the form document (including iframe embeds). */
    private static function enqueue_style() : void
    {
        wp_enqueue_style('tlypay-givewp-checkout', plugins_url('assets/checkout.css', TLYPAY_GIVEWP_FILE), array(), TLYPAY_GIVEWP_VERSION);
    }
    /**
     * Create or reopen the payment for GiveWP's pending donation.
     *
     * @param Donation            $donation Persisted donation.
     * @param array<string,mixed> $gatewayData GiveWP gateway context.
     * @throws PaymentGatewayException When the donation cannot be paid.
     */
    public function createPayment(Donation $donation, $gatewayData) : RedirectOffsite
    {
        global $wpdb;
        $option = \Give\Helpers\Form\Utils::isV3Form($donation->formId) ? 'gateways_v3' : 'gateways';
        if (empty(give_get_option($option, array())[self::ID]) || !$donation->type->isSingle() || $donation->subscriptionId || $donation->mode->isTest() && Target::MODE_TEST !== Target::mode()) {
            throw new PaymentGatewayException(esc_html__('Choose another payment method for this donation.', 'tly-pay-for-givewp'));
        }
        try {
            $creation = new \TlyPay\GiveWp\Checkout\CreationService(new \TlyPay\GiveWp\Checkout\PaymentRepository($wpdb), new Repository(), new Client());
            $mode = give_get_option('tlypay_givewp_mode', 'embedded');
            $row = $creation->create($donation, 'hosted' !== $mode);
            $hosted = \TlyPay\GiveWp\Checkout\HostedCheckoutUrl::build((string) $row['payment_id']);
        } catch (Error) {
            throw new PaymentGatewayException(esc_html__('Your payment could not be opened. Please try again.', 'tly-pay-for-givewp'));
        }
        if (\TlyPay\GiveWp\Checkout\CreationService::embedded_intent($row)) {
            $session = \Give_Session::get_instance();
            $session->maybe_start_session();
            $session->set('tlypay_givewp_window_' . $donation->id, $donation->purchaseKey);
            $url = $this->generateSecureGatewayRouteUrl('openWindow', $donation->id, array('tlypay_givewp_donation' => $donation->id));
            return new RedirectOffsite($url . '#' . wp_parse_url($hosted, \PHP_URL_FRAGMENT));
        }
        return new RedirectOffsite($hosted);
    }
    /**
     * Display the window after GiveWP verifies the donation id and expiration.
     *
     * @param array<string,mixed> $args Signed route arguments.
     */
    protected function openWindow(array $args) : void
    {
        (new \TlyPay\GiveWp\Checkout\EmbeddedCheckout())->launch(absint($args['tlypay_givewp_donation'] ?? 0));
    }
    // phpcs:enable
}

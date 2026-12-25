<?php

/**
 * TLY Pay section of Donations > Settings > Payment Gateways.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Admin;

use TlyPay\GiveWp\Checkout\Appearance;
use TlyPay\GiveWp\Checkout\Gateway;
use TlyPay\GiveWp\Config\Release;
use TlyPay\GiveWp\Config\Repository;
use TlyPay\GiveWp\Config\Service;
use TlyPay\GiveWp\Config\Target;
/** Uses GiveWP's settings form for checkout preferences. */
final class Settings
{
    private const SYNC_ACTION = 'tlypay_givewp_appearance_sync';
    /** Field type GiveWP saves but does not print; the panels render these controls. */
    private const PANEL_FIELD = 'tlypay_givewp_panel_field';
    /** GiveWP's Payment Gateways > Gateways section, where gateways are turned on and labeled. */
    private const GATEWAYS_URL = 'edit.php?post_type=give_forms&page=give-settings&tab=gateways&section=gateways-settings';
    /**
     * Connection and validation services.
     *
     * @param Repository $repository Store credentials.
     * @param Service    $service    Connection validator.
     */
    public function __construct(private readonly Repository $repository, private readonly Service $service)
    {
    }
    /** Register GiveWP's settings section and its account actions. */
    public function register() : void
    {
        (new \TlyPay\GiveWp\Admin\Connect($this->service))->register();
        add_action('admin_post_tlypay_givewp_target', array($this, 'save_target'));
        add_action('admin_post_' . self::SYNC_ACTION, array($this, 'sync_appearance'));
        add_filter('give_get_sections_gateways', static fn(array $sections): array => $sections + array('tlypay_givewp' => 'TLY Pay'));
        add_filter('give_get_settings_gateways', array($this, 'fields'));
        add_action('give_settings_tlypay_givewp_panel', array($this, 'connection'));
        add_action('give_admin_field_tlypay_givewp_coins', array($this, 'render_panels'));
        add_filter('give_admin_settings_sanitize_option_tlypay_givewp_marks', array($this, 'sanitize_marks'));
        add_filter('give_admin_settings_sanitize_option_tlypay_givewp_mode', array($this, 'sanitize_mode'), 10, 3);
        add_filter('give_admin_settings_sanitize_option_tlypay_givewp_names', array($this, 'sanitize_names'), 10, 3);
        add_filter('plugin_action_links_' . plugin_basename(TLYPAY_GIVEWP_FILE), array($this, 'action_links'));
        add_filter('plugin_row_meta', array($this, 'row_links'), 10, 2);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_style'));
    }
    /**
     * Load the settings stylesheet in the page head, so the section is styled while it loads.
     * Enqueued while the section renders, WordPress would print it only at the end of the page.
     */
    public function enqueue_style() : void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only check of the current admin screen.
        $page = sanitize_key(wp_unslash($_GET['page'] ?? ''));
        $section = sanitize_key(wp_unslash($_GET['section'] ?? ''));
        // phpcs:enable
        if ('give-settings' === $page && 'tlypay_givewp' === $section) {
            wp_enqueue_style('tlypay-givewp-admin', plugins_url('assets/admin.css', TLYPAY_GIVEWP_FILE), array(), TLYPAY_GIVEWP_VERSION);
        }
    }
    /** Native Payments section URL, including on sites with WordPress in a subdirectory. */
    public static function settings_url() : string
    {
        return admin_url('edit.php?post_type=give_forms&page=give-settings&tab=gateways&section=tlypay_givewp');
    }
    /**
     * Register appearance fields on GiveWP's existing form.
     *
     * The mode and coin names fields use a type GiveWP saves without printing a row; the
     * Checkout and Checkout appearance panels print their controls under the same names.
     *
     * @param array<array-key,mixed> $sections Existing sections.
     * @return array<array-key,mixed>
     */
    public function fields(array $sections) : array
    {
        if ('tlypay_givewp' !== give_get_current_setting_section()) {
            return $sections;
        }
        return array(array('id' => 'tlypay_givewp_panel', 'type' => 'title'), array('id' => 'tlypay_givewp_mode', 'name' => __('Checkout mode', 'tly-pay-for-givewp'), 'type' => self::PANEL_FIELD, 'default' => 'embedded'), array('id' => 'tlypay_givewp_names', 'name' => __('Coin names', 'tly-pay-for-givewp'), 'type' => self::PANEL_FIELD), array('id' => 'tlypay_givewp_marks', 'name' => __('Checkout appearance', 'tly-pay-for-givewp'), 'type' => 'tlypay_givewp_coins'), array('id' => 'tlypay_givewp_panel', 'type' => 'sectionend'));
    }
    /**
     * Checkout modes with their labels.
     *
     * @return array<string,string>
     */
    private static function checkout_modes() : array
    {
        return array('embedded' => __('Payment window on your site', 'tly-pay-for-givewp'), 'hosted' => __('Hosted page on TLY Pay', 'tly-pay-for-givewp'));
    }
    /**
     * Normalize the submitted icon selection into checkout order.
     *
     * @param mixed $marks Submitted coin symbols.
     */
    public function sanitize_marks(mixed $marks) : string
    {
        $known = \array_keys(Appearance::coins());
        $valid = \is_array($marks) ? \array_intersect($known, \array_filter($marks, 'is_string')) : array();
        return $valid ? \implode(',', $valid) : '-';
    }
    /**
     * Keep the checkout mode to one of the two modes.
     *
     * @param mixed               $value  Cleaned value.
     * @param array<string,mixed> $option Field definition.
     * @param mixed               $raw    Submitted value.
     */
    public function sanitize_mode(mixed $value, array $option, mixed $raw) : string
    {
        return \is_string($raw) && \array_key_exists($raw, self::checkout_modes()) ? $raw : 'embedded';
    }
    /**
     * Store the coin names switch the way GiveWP stores its own checkboxes.
     *
     * @param mixed               $value  Cleaned value.
     * @param array<string,mixed> $option Field definition.
     * @param mixed               $raw    Submitted value.
     */
    public function sanitize_names(mixed $value, array $option, mixed $raw) : string
    {
        return null === $raw ? '' : 'on';
    }
    /** Print the Checkout and Checkout appearance panels in one row of GiveWP's settings table. */
    public function render_panels() : void
    {
        // Sync submits its own form, printed in the footer because forms cannot nest.
        add_action('admin_footer', static fn() => self::action_form('appearance-sync', self::SYNC_ACTION));
        echo '<tr class="tlypay-givewp-row"><td colspan="2"><div class="tlypay-givewp-panels">';
        $this->render_checkout_panel();
        $this->render_appearance_panel();
        echo '</div></td></tr>';
    }
    /** Checkout mode as two cards, with the link to where the gateway is turned on. */
    private function render_checkout_panel() : void
    {
        $mode = (string) give_get_option('tlypay_givewp_mode', 'embedded');
        $mode = \array_key_exists($mode, self::checkout_modes()) ? $mode : 'embedded';
        $descriptions = array('embedded' => __('The payment window opens on your donation form, so donors stay on your site.', 'tly-pay-for-givewp'), 'hosted' => __('Donors pay on the TLY Pay payment page and return to your site afterwards.', 'tly-pay-for-givewp'));
        ?>
		<section class="tlypay-givewp-panel" id="tlypay-givewp-checkout">
			<h2 class="tlypay-givewp-panel__title"><?php 
        esc_html_e('Checkout', 'tly-pay-for-givewp');
        ?></h2>
			<p><?php 
        esc_html_e('Choose where donors pay. The hosted page is also used when the payment window cannot open.', 'tly-pay-for-givewp');
        ?></p>
			<fieldset class="tlypay-givewp-choice">
				<legend class="screen-reader-text"><?php 
        esc_html_e('Checkout mode', 'tly-pay-for-givewp');
        ?></legend>
				<?php 
        foreach (self::checkout_modes() as $value => $label) {
            ?>
					<label class="tlypay-givewp-choice__option">
						<input type="radio" class="tlypay-givewp-choice__input" name="tlypay_givewp_mode" value="<?php 
            echo esc_attr($value);
            ?>"<?php 
            checked($mode, $value);
            ?>>
						<span class="tlypay-givewp-choice__card">
							<span class="tlypay-givewp-choice__title"><?php 
            echo esc_html($label);
            ?></span>
							<span class="tlypay-givewp-choice__text"><?php 
            echo esc_html($descriptions[$value]);
            ?></span>
							<span class="tlypay-givewp-choice__check" aria-hidden="true"></span>
						</span>
					</label>
				<?php 
        }
        ?>
			</fieldset>
			<p class="tlypay-givewp-panel__hint"><a href="<?php 
        echo esc_url(admin_url(self::GATEWAYS_URL));
        ?>"><?php 
        esc_html_e('Turn TLY Pay on or off in Payment Gateways > Gateways', 'tly-pay-for-givewp');
        ?></a></p>
		</section>
		<?php 
    }
    /** Live preview, coin tiles, coin names switch and the store sync. */
    private function render_appearance_panel() : void
    {
        // The joiners wp_sprintf( '%l' ) uses in this locale, read from a list of separator characters.
        $three = \explode("\x1f", wp_sprintf('%l', array("\x1f", "\x1f", "\x1f")));
        $two = \explode("\x1f", wp_sprintf('%l', array("\x1f", "\x1f")));
        $names = array('pattern' => Appearance::names_pattern(), 'fallback' => Appearance::names_fallback(), 'between' => $three[1] ?? ', ', 'betweenLastTwo' => $three[2] ?? ', ', 'betweenOnlyTwo' => $two[1] ?? ', ');
        $coins = Appearance::coins();
        $chosen = \array_keys(\array_filter($coins, static fn(array $coin): bool => $coin['chosen']));
        $shown = 'on' === give_get_option('tlypay_givewp_names');
        $groups = array('accepted' => \array_filter($coins, static fn(array $coin): bool => $coin['accepted']), 'other' => \array_filter($coins, static fn(array $coin): bool => !$coin['accepted']));
        // Until the store reports its coins there is one unnamed group.
        $titles = array() === $groups['accepted'] ? array('other' => '') : array('accepted' => __('Accepted by your TLY Pay store', 'tly-pay-for-givewp'), 'other' => __('Not enabled in your store yet', 'tly-pay-for-givewp'));
        // GiveWP labels the method per form generation; one preview while both labels agree.
        $visual = give_get_gateway_checkout_label(Gateway::ID, 3);
        $legacy = give_get_gateway_checkout_label(Gateway::ID, 2);
        $labels = $visual === $legacy ? array('' => $visual) : array(__('Visual forms', 'tly-pay-for-givewp') => $visual, __('Option-based forms', 'tly-pay-for-givewp') => $legacy);
        ?>
		<section class="tlypay-givewp-panel tlypay-givewp-appearance" id="tlypay-givewp-appearance">
			<h2 class="tlypay-givewp-panel__title"><?php 
        esc_html_e('Checkout appearance', 'tly-pay-for-givewp');
        ?></h2>
			<p><?php 
        esc_html_e('Choose the coin icons donors see for TLY Pay on your donation forms.', 'tly-pay-for-givewp');
        ?></p>
			<div class="tlypay-givewp-stage">
				<span class="tlypay-givewp-stage__label"><?php 
        esc_html_e('Preview', 'tly-pay-for-givewp');
        ?></span>
				<div id="tlypay-givewp-preview" aria-live="polite" data-names="<?php 
        echo esc_attr((string) wp_json_encode($names));
        ?>">
					<?php 
        foreach ($labels as $form_label => $label) {
            ?>
						<div class="tlypay-givewp-preview">
							<span class="tlypay-givewp-preview__radio" aria-hidden="true"></span>
							<div class="tlypay-givewp-preview__body" data-title="<?php 
            echo esc_attr($label);
            ?>" data-form="<?php 
            echo esc_attr((string) $form_label);
            ?>">
								<?php 
            if ('' !== (string) $form_label) {
                ?>
									<span class="tlypay-givewp-preview__form"><?php 
                echo esc_html((string) $form_label);
                ?></span>
								<?php 
            }
            ?>
								<strong class="tlypay-givewp-preview__title"><?php 
            echo esc_html($label);
            ?></strong>
								<span class="tlypay-givewp-preview__icons">
									<?php 
            foreach ($chosen as $mark) {
                ?>
										<img src="<?php 
                echo esc_url($coins[$mark]['src']);
                ?>" alt="<?php 
                echo esc_attr(\strtoupper($mark));
                ?>" width="24" height="24">
									<?php 
            }
            ?>
								</span>
								<?php 
            if ($shown) {
                ?>
									<small class="tlypay-givewp-preview__names"><?php 
                echo esc_html(Appearance::names_text());
                ?></small>
								<?php 
            }
            ?>
							</div>
						</div>
					<?php 
        }
        ?>
				</div>
			</div>
			<fieldset class="tlypay-givewp-picker">
				<legend class="screen-reader-text"><?php 
        esc_html_e('Checkout icons', 'tly-pay-for-givewp');
        ?></legend>
				<?php 
        foreach ($titles as $group => $group_title) {
            ?>
					<?php 
            if (array() === $groups[$group]) {
                continue;
            }
            ?>
					<div class="tlypay-givewp-picker__group">
						<?php 
            if ('' !== $group_title) {
                ?>
							<p class="tlypay-givewp-picker__title"><span class="tlypay-givewp-picker__dot<?php 
                echo 'accepted' === $group ? '' : ' tlypay-givewp-picker__dot--off';
                ?>" aria-hidden="true"></span><?php 
                echo esc_html($group_title);
                ?></p>
						<?php 
            }
            ?>
						<div class="tlypay-givewp-picker__coins">
							<?php 
            foreach ($groups[$group] as $mark => $coin) {
                ?>
								<label class="tlypay-givewp-coin">
									<input type="checkbox" class="tlypay-givewp-coin__input" name="tlypay_givewp_marks[]" value="<?php 
                echo esc_attr($mark);
                ?>" data-src="<?php 
                echo esc_url($coin['src']);
                ?>" data-accepted="<?php 
                echo esc_attr($coin['accepted'] ? '1' : '0');
                ?>" data-order="<?php 
                echo esc_attr((string) \array_search($mark, \array_keys($coins), \true));
                ?>"<?php 
                checked($coin['chosen']);
                ?>>
									<span class="tlypay-givewp-coin__tile">
										<span class="tlypay-givewp-coin__check" aria-hidden="true"><svg viewBox="0 0 12 12" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M2.6 6.3 5 8.6l4.5-5"/></svg></span>
										<img class="tlypay-givewp-coin__icon" src="<?php 
                echo esc_url($coin['src']);
                ?>" alt="" width="26" height="26">
										<span class="tlypay-givewp-coin__name"><?php 
                echo esc_html(\strtoupper($mark));
                ?></span>
									</span>
								</label>
							<?php 
            }
            ?>
						</div>
					</div>
				<?php 
        }
        ?>
			</fieldset>
			<p class="tlypay-givewp-note" id="tlypay-givewp-none"<?php 
        echo array() === $chosen ? '' : ' hidden';
        ?>><?php 
        esc_html_e('No icons selected. Donation forms show the label without coin icons.', 'tly-pay-for-givewp');
        ?></p>
			<div class="tlypay-givewp-text">
				<label class="tlypay-givewp-switch">
					<input type="checkbox" class="tlypay-givewp-switch__input" name="tlypay_givewp_names" value="1" role="switch"<?php 
        checked($shown);
        ?>>
					<span class="tlypay-givewp-switch__track" aria-hidden="true"></span>
					<span><?php 
        esc_html_e('Show coin names under the label', 'tly-pay-for-givewp');
        ?></span>
				</label>
				<p class="tlypay-givewp-panel__hint"><a href="<?php 
        echo esc_url(admin_url(self::GATEWAYS_URL));
        ?>"><?php 
        esc_html_e('Change the label in Payment Gateways > Gateways', 'tly-pay-for-givewp');
        ?></a></p>
			</div>
			<?php 
        if ('' !== $this->repository->get()['api_key']) {
            ?>
			<div class="tlypay-givewp-actions">
				<button type="submit" class="tlypay-givewp-sync" id="tlypay-givewp-sync" form="tlypay-givewp-appearance-sync" title="<?php 
            esc_attr_e('Select exactly the coins your TLY Pay store accepts now', 'tly-pay-for-givewp');
            ?>">
					<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13.5 8a5.5 5.5 0 1 1-1.6-3.9"/><path d="M13.5 2.5v3h-3"/></svg>
					<span><?php 
            esc_html_e('Sync with TLY Pay store', 'tly-pay-for-givewp');
            ?></span>
				</button>
			</div>
			<?php 
        }
        ?>
		</section>
		<?php 
    }
    /** Header, connection status and account panel in the first row of the section's table. */
    public function connection() : void
    {
        if (!current_user_can('manage_give_settings')) {
            return;
        }
        $this->service->refresh();
        $profile = $this->repository->get();
        $connected = '' !== $profile['api_key'];
        $ready = $connected && $this->service->payments_ready();
        $gateways = array(give_get_option('gateways', array()), give_get_option('gateways_v3', array()));
        $enabled = !empty($gateways[0][Gateway::ID]) || !empty($gateways[1][Gateway::ID]);
        $url = add_query_arg(array('action' => 'tlypay_givewp_connect', '_wpnonce' => wp_create_nonce('tlypay_givewp_connect')), admin_url('admin-post.php'));
        \TlyPay\GiveWp\Admin\Connect::enqueue_script(array('connectUrl' => add_query_arg('popup', '1', $url), 'settingsUrl' => self::settings_url(), 'windowName' => \TlyPay\GiveWp\Admin\Connect::WINDOW_NAME, 'features' => 'popup,width=520,height=720', 'channel' => \TlyPay\GiveWp\Admin\Connect::CHANNEL, 'storageKey' => \TlyPay\GiveWp\Admin\Connect::STORAGE_KEY));
        wp_enqueue_script('tlypay-givewp-appearance', plugins_url('build/appearance.js', TLYPAY_GIVEWP_FILE), array(), TLYPAY_GIVEWP_VERSION, \true);
        if (!$connected) {
            $status = array('off', __('Not connected', 'tly-pay-for-givewp'));
            $heading = __('Connect your TLY Pay account', 'tly-pay-for-givewp');
        } elseif (!$ready) {
            $status = array('warn', __('Needs attention', 'tly-pay-for-givewp'));
            $heading = __('TLY Pay is unavailable on donation forms', 'tly-pay-for-givewp');
        } elseif (!$enabled) {
            $status = array('pending', __('Not on in your forms', 'tly-pay-for-givewp'));
            $heading = __('Your store is connected', 'tly-pay-for-givewp');
        } else {
            $status = array('ok', __('Connected', 'tly-pay-for-givewp'));
            $heading = __('Your store is connected', 'tly-pay-for-givewp');
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only completion feedback; retry validates its nonce and session separately.
        $result = sanitize_key(wp_unslash($_GET['tly_result'] ?? ''));
        $retry = sanitize_text_field(wp_unslash($_GET['tly_retry'] ?? ''));
        // phpcs:enable
        $complete = Release::complete();
        ?>
		<tr class="tlypay-givewp-row"><td colspan="2">
		<div class="tlypay-givewp-admin">
			<header class="tlypay-givewp-hero">
				<span class="tlypay-givewp-hero__mark"><img src="<?php 
        echo esc_url(plugins_url('assets/images/tly-pay-mark.svg', TLYPAY_GIVEWP_FILE));
        ?>" alt="" width="48" height="23"></span>
				<div class="tlypay-givewp-hero__body">
					<h2 class="tlypay-givewp-hero__title"><?php 
        esc_html_e('TLY Pay for GiveWP', 'tly-pay-for-givewp');
        ?></h2>
					<p class="tlypay-givewp-hero__subtitle"><?php 
        esc_html_e('Accept crypto donations. Donations complete automatically when a payment is confirmed.', 'tly-pay-for-givewp');
        ?></p>
					<div class="tlypay-givewp-hero__status">
						<span class="tlypay-givewp-status tlypay-givewp-status--<?php 
        echo esc_attr($status[0]);
        ?>"><span class="tlypay-givewp-status__dot" aria-hidden="true"></span><?php 
        echo esc_html($status[1]);
        ?></span>
						<?php 
        if ($connected && '' !== \TlyPay\GiveWp\Admin\Connect::account_url()) {
            ?>
							<a class="button" href="<?php 
            echo esc_url(\TlyPay\GiveWp\Admin\Connect::console_url());
            ?>" target="_blank" rel="noopener noreferrer"><?php 
            esc_html_e('Open TLY Pay account', 'tly-pay-for-givewp');
            ?></a>
						<?php 
        }
        ?>
					</div>
				</div>
			</header>
			<?php 
        if ('' !== $result) {
            $this->render_feedback($result);
        } elseif ('' !== $profile['last_err']) {
            $this->render_feedback($profile['last_err']);
        }
        ?>
			<section class="tlypay-givewp-panel" id="tlypay-givewp-account">
				<h2 class="tlypay-givewp-panel__title"><?php 
        echo esc_html($heading);
        ?></h2>
				<?php 
        if (!$complete) {
            ?>
					<p><?php 
            esc_html_e('Install the current TLY Pay release ZIP to connect your account.', 'tly-pay-for-givewp');
            ?></p>
				<?php 
        } elseif (!$connected) {
            ?>
					<p><?php 
            esc_html_e('Authorize this website in TLY Pay. The plugin receives and saves the configuration for you.', 'tly-pay-for-givewp');
            ?></p>
					<ol>
						<li><?php 
            esc_html_e('A TLY Pay window opens. Sign in to your account; if your browser blocks the window, the same steps continue in this tab.', 'tly-pay-for-givewp');
            ?></li>
						<li><?php 
            esc_html_e('Check the website and payment permissions, then approve the connection.', 'tly-pay-for-givewp');
            ?></li>
						<li><?php 
            esc_html_e('This page updates automatically. Then turn TLY Pay on in Payment Gateways > Gateways.', 'tly-pay-for-givewp');
            ?></li>
					</ol>
					<p class="tlypay-givewp-panel__hint"><?php 
            esc_html_e('Your site needs HTTPS, pretty permalinks, and the same currency as your TLY Pay store.', 'tly-pay-for-givewp');
            ?></p>
				<?php 
        } elseif (!$ready) {
            ?>
					<p><?php 
            esc_html_e('Donors cannot choose TLY Pay until this is fixed. Follow the message above, then reload this page. If the problem continues, reconnect your account.', 'tly-pay-for-givewp');
            ?></p>
				<?php 
        } elseif (!$enabled) {
            ?>
					<p><?php 
            echo esc_html((string) $profile['display_name']);
            ?> &mdash; <?php 
            esc_html_e('Turn TLY Pay on so donors can choose it on your donation forms.', 'tly-pay-for-givewp');
            ?> <a href="<?php 
            echo esc_url(admin_url(self::GATEWAYS_URL));
            ?>"><?php 
            esc_html_e('Open Payment Gateways > Gateways', 'tly-pay-for-givewp');
            ?></a></p>
				<?php 
        } else {
            ?>
					<p><?php 
            echo esc_html((string) $profile['display_name']);
            ?> &mdash; <?php 
            esc_html_e('Donors can pay with TLY Pay on your donation forms, and donations complete when payments are confirmed.', 'tly-pay-for-givewp');
            ?></p>
				<?php 
        }
        ?>
				<div role="status" aria-live="polite">
					<p id="tlypay-givewp-connect-status" class="tlypay-givewp-panel__hint" hidden><?php 
        esc_html_e('Finish the connection in the TLY Pay window.', 'tly-pay-for-givewp');
        ?> <a href="<?php 
        echo esc_url(self::settings_url());
        ?>"><?php 
        esc_html_e('Refresh status', 'tly-pay-for-givewp');
        ?></a></p>
				</div>
				<?php 
        if ($complete) {
            ?>
					<p class="tlypay-givewp-panel__actions">
						<a class="<?php 
            echo esc_attr($ready ? 'button' : 'button button-primary');
            ?> tlypay-givewp-connect-link" href="<?php 
            echo esc_url($url);
            ?>"><?php 
            echo esc_html($connected ? __('Reconnect account', 'tly-pay-for-givewp') : __('Connect account', 'tly-pay-for-givewp'));
            ?></a>
						<?php 
            if (\preg_match('/^[A-Za-z0-9_-]{43}$/D', $retry)) {
                echo '<button class="button" form="tlypay-givewp-retry">' . esc_html__('Retry connection', 'tly-pay-for-givewp') . '</button>';
                add_action('admin_footer', static fn() => self::action_form('retry', 'tlypay_givewp_connect_retry', 'state', $retry));
            }
            ?>
					</p>
					<?php 
            $this->render_advanced($connected);
            ?>
				<?php 
        }
        ?>
			</section>
		</div>
		</td></tr>
		<?php 
    }
    /**
     * Collapsed account options: the TLY Pay site while disconnected, disconnecting while connected.
     *
     * @param bool $connected Whether an account is connected.
     */
    private function render_advanced(bool $connected) : void
    {
        $test = Target::MODE_TEST === Target::mode();
        ?>
		<details class="tlypay-givewp-advanced">
			<summary><?php 
        esc_html_e('Advanced', 'tly-pay-for-givewp');
        ?></summary>
			<?php 
        if ($connected) {
            ?>
				<p><?php 
            esc_html_e('Disconnecting stops TLY Pay on your donation forms. Donations and their payment history stay on this site.', 'tly-pay-for-givewp');
            ?></p>
				<p class="tlypay-givewp-panel__actions">
					<label><input type="checkbox" name="confirm" value="1" form="tlypay-givewp-disconnect" required> <?php 
            esc_html_e('Stop offering TLY Pay at checkout', 'tly-pay-for-givewp');
            ?></label>
					<button class="button tlypay-givewp-danger" form="tlypay-givewp-disconnect"><?php 
            esc_html_e('Disconnect', 'tly-pay-for-givewp');
            ?></button>
				</p>
				<?php 
            add_action('admin_footer', static fn() => self::action_form('disconnect', 'tlypay_givewp_disconnect'));
            ?>
			<?php 
        } else {
            ?>
				<p>
					<?php 
            /* translators: %s: TLY Pay site name, Standard or Test. */
            echo esc_html(\sprintf(__('TLY Pay site: %s.', 'tly-pay-for-givewp'), $test ? __('Test', 'tly-pay-for-givewp') : __('Standard', 'tly-pay-for-givewp')));
            echo ' ';
            esc_html_e('The test site is for trying payments without real funds; connect to the standard site to take real donations.', 'tly-pay-for-givewp');
            ?>
				</p>
				<p class="tlypay-givewp-panel__actions"><button class="button" form="tlypay-givewp-site"><?php 
            echo esc_html($test ? __('Use standard site', 'tly-pay-for-givewp') : __('Use test site', 'tly-pay-for-givewp'));
            ?></button></p>
				<?php 
            add_action('admin_footer', static fn() => self::action_form('site', 'tlypay_givewp_target', 'target_mode', $test ? 'standard' : 'test'));
            ?>
			<?php 
        }
        ?>
		</details>
		<?php 
    }
    /**
     * Separate account actions from GiveWP's settings save.
     *
     * @param string $id Form suffix.
     * @param string $action Admin action.
     * @param string $key Optional hidden field.
     * @param string $value Field value.
     */
    private static function action_form(string $id, string $action, string $key = '', string $value = '') : void
    {
        echo '<form id="tlypay-givewp-' . esc_attr($id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr($action) . '">';
        // Without a referer field: GiveWP treats a request carrying one as a save of its settings section.
        wp_nonce_field($action, '_wpnonce', \false);
        if ('' !== $key) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        }
        echo '</form>';
    }
    /**
     * Returns a nonce-protected start URL for native WordPress action links.
     * The connect script opens the popup from links carrying the tlypay-givewp-connect-link class.
     */
    private static function connect_url() : string
    {
        return wp_nonce_url(add_query_arg('action', 'tlypay_givewp_connect', admin_url('admin-post.php')), 'tlypay_givewp_connect');
    }
    /**
     * Adds the primary action beside Activate/Deactivate.
     *
     * @param array<string, string> $links Existing plugin links.
     * @return array<string, string>
     */
    public function action_links(array $links) : array
    {
        if (!current_user_can('manage_give_settings')) {
            return $links;
        }
        if ('' === $this->repository->get()['api_key']) {
            return array('tlypay_givewp_setup' => '<a class="tlypay-givewp-connect-link" href="' . esc_url(self::connect_url()) . '">' . esc_html__('Connect account', 'tly-pay-for-givewp') . '</a>') + $links;
        }
        return array('tlypay_givewp_orders' => '<a href="' . esc_url(admin_url('edit.php?post_type=give_forms&page=give-payment-history')) . '">' . esc_html__('Donations', 'tly-pay-for-givewp') . '</a>', 'tlypay_givewp_setup' => '<a href="' . esc_url(self::settings_url()) . '">' . esc_html__('Settings', 'tly-pay-for-givewp') . '</a>') + $links;
    }
    /**
     * Adds a discoverable guide beside the plugin version and author.
     *
     * @param array<string> $links Existing metadata links.
     * @param string        $file Plugin basename.
     * @return array<string>
     */
    public function row_links(array $links, string $file) : array
    {
        if (plugin_basename(TLYPAY_GIVEWP_FILE) !== $file || !current_user_can('manage_give_settings')) {
            return $links;
        }
        $links[] = '<a href="' . esc_url(self::settings_url()) . '">' . esc_html__('Setup guide', 'tly-pay-for-givewp') . '</a>';
        if ('' !== \TlyPay\GiveWp\Admin\Connect::account_url()) {
            $links[] = '<a href="' . esc_url(\TlyPay\GiveWp\Admin\Connect::console_url()) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('TLY Pay account', 'tly-pay-for-givewp') . '</a>';
        }
        return $links;
    }
    /**
     * Re-reads the Store through the connection check, then saves the coins it accepts now as the
     * checkout icons. A failed check reports its result code and keeps the previous choice. The
     * title and the coin names switch are not changed.
     */
    public function sync_appearance() : void
    {
        if (!current_user_can('manage_give_settings')) {
            wp_die(esc_html__('You are not allowed to change TLY Pay settings.', 'tly-pay-for-givewp'), '', array('response' => 403));
        }
        check_admin_referer(self::SYNC_ACTION);
        $result = $this->service->refresh();
        if (\is_string($result)) {
            $code = $result;
        } else {
            $marks = \array_keys(\array_filter(Appearance::coins($result), static fn(array $coin): bool => $coin['accepted']));
            // An empty selection is stored as '-', which GiveWP keeps instead of deleting the setting.
            $selection = array() === $marks ? '-' : \implode(',', $marks);
            give_update_option('tlypay_givewp_marks', $selection);
            $code = give_get_option('tlypay_givewp_marks') === $selection ? 'appearance_synced' : 'persistence_failed';
        }
        wp_safe_redirect(add_query_arg('tly_result', $code, self::settings_url()));
        exit;
    }
    /** Switch sites only while disconnected. */
    public function save_target() : void
    {
        if (!current_user_can('manage_give_settings')) {
            wp_die(esc_html__('You are not allowed to change TLY Pay settings.', 'tly-pay-for-givewp'));
        }
        check_admin_referer('tlypay_givewp_target');
        $mode = sanitize_key(wp_unslash($_POST['target_mode'] ?? ''));
        $ok = '' === $this->repository->get()['api_key'] && Target::save($mode);
        wp_safe_redirect(add_query_arg('tly_result', $ok ? 'target_saved' : 'target_invalid', self::settings_url()));
        exit;
    }
    /**
     * Renders non-sensitive validation feedback.
     *
     * @param string $code Stable feedback code.
     */
    private function render_feedback(string $code) : void
    {
        if ('' === $code) {
            return;
        }
        // A refused connection is started again; a failed check clears itself once the currencies match.
        $currency = __('Use the same store currency in GiveWP and your TLY Pay store. You do not need to reconnect: TLY Pay will return to checkout after the next automatic check, or when you reload this page.', 'tly-pay-for-givewp');
        $invalid = __('TLY Pay returned an unexpected response. Your previous settings were kept.', 'tly-pay-for-givewp');
        $messages = array('platform_store_inactive' => __('Activate your store in TLY Pay, then reconnect.', 'tly-pay-for-givewp'), 'platform_currency_mismatch' => __('Use the same store currency in GiveWP and your TLY Pay store, then reconnect.', 'tly-pay-for-givewp'), 'platform_webhook_mismatch' => __('In TLY Pay, open Integrations > Webhooks and enable payment notifications for this website. Then reconnect TLY Pay.', 'tly-pay-for-givewp'), 'connection_unavailable' => __('Connection is unavailable. Install the current TLY Pay plugin release.', 'tly-pay-for-givewp'), 'connection_expired' => __('This connection request expired. Start the connection again.', 'tly-pay-for-givewp'), 'connection_cancelled' => __('The connection was cancelled. Your existing settings were kept.', 'tly-pay-for-givewp'), 'saved' => __('TLY Pay is connected and verified.', 'tly-pay-for-givewp'), 'disconnected' => __('TLY Pay was disconnected. Connect an account to accept payments again.', 'tly-pay-for-givewp'), 'target_saved' => __('Site saved. Connect your account.', 'tly-pay-for-givewp'), 'connection_changed' => __('Your store connection changed during the check. Sync again to update the checkout icons.', 'tly-pay-for-givewp'), 'appearance_synced' => __('Checkout icons now match the coins your TLY Pay store accepts.', 'tly-pay-for-givewp'), 'target_invalid' => __('Choose Standard or Test.', 'tly-pay-for-givewp'), 'disconnect_unconfirmed' => __('Check "Stop offering TLY Pay at checkout" before disconnecting.', 'tly-pay-for-givewp'), 'api_key_required' => __('Reconnect your TLY Pay account to restore payment access.', 'tly-pay-for-givewp'), 'invalid_api_key' => __('Your TLY Pay connection key is no longer valid. Reconnect your account.', 'tly-pay-for-givewp'), 'unauthorized' => __('TLY Pay rejected your store\'s connection. Reconnect your account to authorize this store again.', 'tly-pay-for-givewp'), 'forbidden' => __('Payment permissions are missing. Reconnect TLY Pay and approve the requested permissions.', 'tly-pay-for-givewp'), 'store_inactive' => __('Your store is inactive in TLY Pay. Activate it in your account, then reload this page.', 'tly-pay-for-givewp'), 'fiat_required' => $currency, 'currency_mismatch' => $currency, 'store_identity_mismatch' => __('You signed in to a different TLY Pay store than the one connected to this website. Disconnect first before connecting another store. Your previous settings were kept.', 'tly-pay-for-givewp'), 'webhook_endpoint_id_required' => __('Payment notifications are not fully set up. Reconnect your TLY Pay account.', 'tly-pay-for-givewp'), 'invalid_webhook_endpoint_id' => $invalid, 'webhook_endpoint_mismatch' => __('Payment notifications for this website were not found in TLY Pay. Reconnect TLY Pay to restore them.', 'tly-pay-for-givewp'), 'webhook_secret_invalid' => __('Your payment notification settings changed in TLY Pay. Reconnect TLY Pay to update them.', 'tly-pay-for-givewp'), 'duplicate_webhook_secret' => $invalid, 'webhook_endpoint_inactive' => __('Payment notifications are disabled in TLY Pay. Enable them in your account, then reload this page.', 'tly-pay-for-givewp'), 'invalid_webhook_binding' => $invalid, 'https_required' => __('TLY Pay needs a public https:// address to send payment notifications, so local or IP addresses such as http://127.0.0.1 cannot be connected. Set your WordPress Address and Site Address in Settings > General to a public https:// URL, then connect again.', 'tly-pay-for-givewp'), 'webhook_route_invalid' => __('Change your permalink structure from Plain to another option under Settings > Permalinks so TLY Pay can send payment updates to your site.', 'tly-pay-for-givewp'), 'invalid_webhook_secret' => $invalid, 'invalid_store_context' => $invalid, 'invalid_webhook_response' => $invalid, 'unavailable' => __('TLY Pay is temporarily unavailable. Your connection is still saved. Reload this page to check again.', 'tly-pay-for-givewp'), 'upstream_unavailable' => \sprintf(
            /* translators: %s: TLY Pay API host name, such as api.example.com. */
            __('Your website could not reach TLY Pay at %s. Check with your hosting provider that outbound HTTPS is allowed and SSL certificates are up to date, then try again. Your previous settings were kept.', 'tly-pay-for-givewp'),
            (string) wp_parse_url(Release::api_origin(), \PHP_URL_HOST)
        ), 'invalid_response' => $invalid, 'persistence_failed' => __('WordPress could not save your settings. Try again. Your previous settings were kept.', 'tly-pay-for-givewp'));
        $message = $messages[$code] ?? __('TLY Pay could not verify the connection. Reload this page to check again. If the problem continues, reconnect TLY Pay.', 'tly-pay-for-givewp');
        $class = \in_array($code, array('saved', 'disconnected', 'target_saved', 'appearance_synced'), \true) ? 'notice notice-success inline' : 'notice notice-error inline';
        echo '<div class="' . esc_attr($class) . '"><p>' . esc_html($message) . '</p></div>';
    }
}

<?php

/**
 * WordPress-owned authorization state and server-side credential exchange.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Admin;

use TlyPay\GiveWp\Api\Client;
use TlyPay\GiveWp\Api\Error as ApiError;
use TlyPay\GiveWp\Config\Release;
use TlyPay\GiveWp\Config\Repository;
use TlyPay\GiveWp\Config\Service;
use TlyPay\GiveWp\Config\Target;
use TlyPay\GiveWp\Config\ValidationError;
/** Connects the current WordPress administrator to their TLY Pay account. */
final class Connect
{
    /**
     * Initializes account authorization.
     *
     * @param Service $service Connection validator.
     */
    public function __construct(private readonly Service $service)
    {
    }
    public const WINDOW_NAME = 'tlypay-givewp-connect';
    public const CHANNEL = 'tlypay-givewp-connect';
    public const STORAGE_KEY = 'tlypay-givewp-connect-result';
    public const SCRIPT = 'tlypay-givewp-admin-connect';
    /** Registers authenticated start, return, retry and disconnect handlers. */
    public function register() : void
    {
        add_action('admin_post_tlypay_givewp_connect', array($this, 'start'));
        add_action('admin_post_tlypay_givewp_connect_retry', array($this, 'retry'));
        add_action('admin_post_tlypay_givewp_disconnect', array($this, 'disconnect'));
        add_action('admin_post_tlypay_givewp_connect_return', array($this, 'complete'));
        add_action('admin_post_nopriv_tlypay_givewp_connect_return', 'auth_redirect');
    }
    /** Returns the configured app Origin for links that open the merchant's TLY Pay. */
    public static function console_url() : string
    {
        return Release::console_origin();
    }
    /** Returns the configured account setup URL. */
    public static function account_url() : string
    {
        return '' === Release::console_origin() ? '' : Release::console_origin() . '/connect/givewp';
    }
    /** Returns the exact WordPress callback. */
    public static function callback_url() : string
    {
        return add_query_arg('action', 'tlypay_givewp_connect_return', admin_url('admin-post.php'));
    }
    /**
     * Starts a connection after an explicit administrator action.
     *
     * The popup flag only shapes how this WordPress site ends the flow; the
     * callback sent to the app never changes.
     */
    public function start() : void
    {
        $this->require_permission();
        check_admin_referer('tlypay_givewp_connect');
        $popup = '1' === sanitize_key(wp_unslash($_GET['popup'] ?? ''));
        if (!Release::complete()) {
            $this->finish('connection_unavailable', '', $popup);
        }
        $webhook_url = get_rest_url(null, 'tlypay-givewp/v1/webhook');
        if ('https' !== wp_parse_url($webhook_url, \PHP_URL_SCHEME)) {
            $this->finish('https_required', '', $popup);
        }
        if (wp_parse_url($webhook_url, \PHP_URL_QUERY)) {
            $this->finish('webhook_route_invalid', '', $popup);
        }
        $session = \WP_Session_Tokens::get_instance(get_current_user_id())->get(wp_get_session_token());
        $session_expires = (int) ($session['expiration'] ?? 0);
        $now = \time();
        if ($session_expires <= $now) {
            $this->finish('connection_expired', '', $popup);
        }
        // One fixed deadline from the start: the return and every retry keep it, so the authorization
        // never outlives the packaged window, however long the WordPress session lasts.
        $expires_at = \min($session_expires, $now + Release::connection_ttl_secs());
        $state = self::random_token();
        $verifier = self::random_token();
        $pending = array('user_id' => get_current_user_id(), 'session_hash' => \hash('sha256', wp_get_session_token()), 'verifier' => $verifier, 'expires_at' => $expires_at, 'popup' => $popup, 'target' => Target::mode());
        if (!set_transient(self::state_key($state), $pending, \max(1, (int) $pending['expires_at'] - \time()))) {
            $this->finish('persistence_failed', '', $popup);
        }
        $previous = get_transient(self::active_key());
        if (!set_transient(self::active_key(), $state, \max(1, $expires_at - \time()))) {
            delete_transient(self::state_key($state));
            $this->finish('persistence_failed', '', $popup);
        }
        if (\is_string($previous)) {
            delete_transient(self::state_key($previous));
        }
        // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE uses base64url encoding.
        $connection = (new Repository())->get();
        $url = add_query_arg(array('state' => $state, 'code_challenge' => \rtrim(\strtr(\base64_encode(\hash('sha256', $verifier, \true)), '+/', '-_'), '='), 'redirect_uri' => self::callback_url(), 'webhook_url' => $webhook_url, 'currency' => give_get_currency(), 'bound_store_id' => (string) $connection['store_ref']), self::account_url());
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Exact packaged Console Origin plus validated parameters, never a submitted destination.
        wp_redirect($url);
        exit;
    }
    /**
     * Exchanges a proof-bound code and validates the resulting connection.
     *
     * @throws ValidationError Handled locally as connection feedback.
     */
    public function complete() : void
    {
        $this->require_permission();
        // The return is a cross-site GET from the app; the state transient bound to the administrator Session replaces a nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- State transient verified below.
        $state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Code is only exchanged after the state check.
        $code = sanitize_text_field(wp_unslash($_GET['code'] ?? ''));
        // Without a matching pending authorization the window this return runs in is unknown (popup null).
        if (1 !== \preg_match('/^[A-Za-z0-9_-]{43}$/D', $state)) {
            $this->finish('connection_expired', '', null);
        }
        $pending = get_transient(self::state_key($state));
        if (get_transient(self::active_key()) !== $state || !\is_array($pending) || (int) $pending['expires_at'] <= \time() || get_current_user_id() !== $pending['user_id'] || !\hash_equals((string) $pending['session_hash'], \hash('sha256', wp_get_session_token()))) {
            $this->finish('connection_expired', '', null);
        }
        $popup = \true === ($pending['popup'] ?? \false);
        if (!self::same_site($pending)) {
            $this->clear_pending($state);
            $this->finish('connection_expired', '', $popup);
        }
        if ('' === $code) {
            $this->clear_pending($state);
            $this->finish('connection_cancelled', '', $popup);
        }
        if (isset($pending['code']) && !\hash_equals((string) $pending['code'], $code)) {
            $this->finish('connection_expired', '', $popup);
        }
        if (!isset($pending['code'])) {
            $pending['code'] = $code;
            if (!set_transient(self::state_key($state), $pending, \max(1, (int) $pending['expires_at'] - \time()))) {
                $this->finish('persistence_failed', '', $popup);
            }
        }
        try {
            $this->exchange_and_save($state, $pending);
        } catch (ApiError|ValidationError $err) {
            $this->fail($state, $err, $popup);
        }
        $this->clear_pending($state);
        $this->finish('saved', '', $popup);
    }
    /**
     * Keeps the proof-bound authorization only when another attempt can succeed.
     *
     * A lost response, an outage or a validation failure the merchant can correct in
     * TLY Pay keeps the retry; a rejected authorization or binding is final and needs a new
     * connection, so its pending state is dropped instead of inviting futile retries.
     *
     * @param string                   $state Local authorization reference.
     * @param ApiError|ValidationError $err Failure.
     * @param bool                     $popup Whether this flow runs in the window the settings page opened.
     */
    private function fail(string $state, ApiError|ValidationError $err, bool $popup) : never
    {
        if (!self::retryable($err)) {
            $this->clear_pending($state);
            $this->finish($err->public_code, '', $popup);
        }
        $this->finish($err->public_code, $state, $popup);
    }
    /**
     * Classifies a connection failure as worth another attempt with the same proof.
     *
     * @param ApiError|ValidationError $err Failure.
     */
    public static function retryable(ApiError|ValidationError $err) : bool
    {
        $code = $err->public_code;
        if (\str_starts_with($code, 'platform_') || \in_array($code, array('unauthorized', 'forbidden', 'not_found'), \true)) {
            return \false;
        }
        if ($err instanceof ApiError && !$err->retryable && null !== $err->http_status && $err->http_status >= 400 && $err->http_status < 500) {
            return \false;
        }
        return \true;
    }
    /** Forgets the local connection after a confirmed administrator request. */
    public function disconnect() : void
    {
        $this->require_permission();
        check_admin_referer('tlypay_givewp_disconnect');
        if ('1' !== sanitize_key(wp_unslash($_POST['confirm'] ?? ''))) {
            $this->finish('disconnect_unconfirmed');
        }
        $active = get_transient(self::active_key());
        if (\is_string($active)) {
            $this->clear_pending($active);
        }
        try {
            $this->service->disconnect();
        } catch (ValidationError $err) {
            $this->finish($err->public_code);
        }
        $this->finish('disconnected');
    }
    /** Retries exchange or validation using the same proof-bound authorization. */
    public function retry() : void
    {
        $this->require_permission();
        check_admin_referer('tlypay_givewp_connect_retry');
        $state = sanitize_text_field(wp_unslash($_POST['state'] ?? ''));
        $pending = get_transient(self::state_key($state));
        if (get_transient(self::active_key()) !== $state || !\is_array($pending) || (int) $pending['expires_at'] <= \time() || !isset($pending['code']) || get_current_user_id() !== $pending['user_id'] || !\hash_equals((string) $pending['session_hash'], \hash('sha256', wp_get_session_token()))) {
            $this->finish('connection_expired');
        }
        if (!self::same_site($pending)) {
            $this->clear_pending($state);
            $this->finish('connection_expired');
        }
        try {
            $this->exchange_and_save($state, $pending);
        } catch (ApiError|ValidationError $err) {
            $this->fail($state, $err, \false);
        }
        $this->clear_pending($state);
        $this->finish('saved');
    }
    /**
     * Persists recovered credentials before validating and installing them.
     *
     * @param string               $state Local authorization reference.
     * @param array<string, mixed> $pending Session-bound proof and optional credentials.
     * @throws ApiError|ValidationError When exchange, persistence or validation fails.
     */
    private function exchange_and_save(string $state, array $pending) : void
    {
        if (!isset($pending['credentials'])) {
            $pending['credentials'] = (new Client())->exchange_connection((string) $pending['code'], (string) $pending['verifier'], self::callback_url(), (string) (new Repository())->get()['api_key']);
            if (!set_transient(self::state_key($state), $pending, \max(1, (int) $pending['expires_at'] - \time()))) {
                throw new ValidationError('persistence_failed');
            }
        }
        if (get_transient(self::active_key()) !== $state) {
            throw new ValidationError('connection_expired');
        }
        $this->save_credentials($pending['credentials']);
    }
    /**
     * Applies the complete server-authorized credential set, including completed rotation.
     *
     * @param array<string, mixed> $credentials Exchanged credentials.
     */
    private function save_credentials(array $credentials) : void
    {
        $credentials['replace_pending_webhook_secret'] = \true;
        $this->service->save($credentials);
        $this->service->synchronize();
    }
    /** Checks local authority before any credentials are created or saved. */
    private function require_permission() : void
    {
        if (!current_user_can('manage_give_settings')) {
            wp_die(esc_html__('You are not allowed to connect this store.', 'tly-pay-for-givewp'), '', array('response' => 403));
        }
    }
    /**
     * Returns to the settings page, or hands the result to the opener from a popup.
     *
     * When the window is unknown (an expired, superseded or foreign return, $popup null) the result
     * page relays the result and closes a popup; a tab that cannot close goes on to the settings page
     * itself, so a popup never ends up showing the admin area.
     *
     * @param string    $result Non-sensitive result code.
     * @param string    $retry_state Pending validation reference.
     * @param bool|null $popup Whether this flow runs in the window the settings page opened; null when unknown.
     */
    private function finish(string $result, string $retry_state = '', ?bool $popup = \false) : never
    {
        if (\false !== $popup) {
            nocache_headers();
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup built from escaped fragments and the WordPress script loader output only.
            wp_die(self::popup_result_markup($result, $retry_state, null === $popup), esc_html__('TLY Pay connection', 'tly-pay-for-givewp'), array('response' => 200));
        }
        wp_safe_redirect(self::result_url($result, $retry_state));
        exit;
    }
    /**
     * Registers and enqueues the built connection script with its page configuration.
     *
     * The settings page and the onboarding banner pass the popup configuration; the popup
     * result page passes the result to relay. The configuration never carries credentials.
     *
     * @param array<string, mixed> $config Values exposed as window.tlypayGiveWpConnect.
     */
    public static function enqueue_script(array $config) : void
    {
        $asset = (require \dirname(__DIR__, 2) . '/build/admin-connect.asset.php');
        wp_register_script(self::SCRIPT, plugins_url('build/admin-connect.js', TLYPAY_GIVEWP_FILE), $asset['dependencies'], $asset['version'], \true);
        wp_add_inline_script(self::SCRIPT, 'window.tlypayGiveWpConnect = ' . wp_json_encode($config) . ';', 'before');
        wp_enqueue_script(self::SCRIPT);
    }
    /**
     * Names the Settings tab view for one connection result.
     *
     * @param string $result Non-sensitive result code.
     * @param string $retry_state Pending validation reference.
     */
    public static function result_url(string $result, string $retry_state = '') : string
    {
        return add_query_arg(array('tly_result' => $result, 'tly_retry' => $retry_state), \TlyPay\GiveWp\Admin\Settings::settings_url());
    }
    /**
     * Result page for the popup: the enqueued connection script, printed by the WordPress
     * script loader in result mode, relays the result to the settings tab on this same origin
     * and then tries to close. The app window is cross-origin and its opener link is severed,
     * so nothing here depends on window.opener. With a fallback the script sends a window that
     * is still open shortly after closing (a normal tab) on to the settings page.
     *
     * @param string $result Non-sensitive result code.
     * @param string $retry_state Pending validation reference.
     * @param bool   $fallback Whether the window may be a normal tab instead of the popup.
     */
    private static function popup_result_markup(string $result, string $retry_state, bool $fallback) : string
    {
        $config = array('channel' => self::CHANNEL, 'storageKey' => self::STORAGE_KEY, 'result' => array('type' => 'tlypay-givewp-connect-result', 'result' => $result, 'retry' => $retry_state));
        if ($fallback) {
            $config['fallbackUrl'] = self::result_url($result, $retry_state);
        }
        self::enqueue_script($config);
        \ob_start();
        wp_print_scripts(array(self::SCRIPT));
        $scripts = (string) \ob_get_clean();
        $status = 'saved' === $result ? __('Your store is connected to TLY Pay.', 'tly-pay-for-givewp') : __('The connection did not complete. Return to GiveWP to see the details and try again.', 'tly-pay-for-givewp');
        return '<p>' . esc_html($status) . '</p>' . '<p><a class="button button-primary" href="' . esc_url(self::result_url($result, $retry_state)) . '">' . esc_html__('Return to GiveWP', 'tly-pay-for-givewp') . '</a></p>' . '<p>' . esc_html__('You can close this window.', 'tly-pay-for-givewp') . '</p>' . $scripts;
    }
    /**
     * Clears completed authorization state without cancelling a newer tab.
     *
     * @param string $state Completed browser state.
     */
    private function clear_pending(string $state) : void
    {
        delete_transient(self::state_key($state));
        if (get_transient(self::active_key()) === $state) {
            delete_transient(self::active_key());
        }
    }
    /**
     * Whether an authorization was started for the TLY Pay site (standard or test) in effect now;
     * its code was issued there and cannot be exchanged with the other site.
     *
     * @param array<string, mixed> $pending Pending authorization.
     */
    private static function same_site(array $pending) : bool
    {
        return Target::mode() === ($pending['target'] ?? null);
    }
    /** Identifies the current authorization in this administrator Session. */
    private static function active_key() : string
    {
        return 'tlypay_givewp_connect_active_' . \hash('sha256', get_current_user_id() . '|' . wp_get_session_token());
    }
    /** Generates a PKCE verifier or browser state. */
    private static function random_token() : string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Cryptographic token encoding.
        return \rtrim(\strtr(\base64_encode(\random_bytes(32)), '+/', '-_'), '=');
    }
    /**
     * Names the pending authorization record.
     *
     * @param string $state Browser state, not a credential.
     */
    private static function state_key(string $state) : string
    {
        return 'tlypay_givewp_connect_' . \hash('sha256', $state);
    }
}

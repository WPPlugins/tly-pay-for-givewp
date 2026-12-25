<?php

/**
 * Coin selection shared by both GiveWP checkout forms.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use TlyPay\GiveWp\Config\Repository;
/** Maps the store's payable assets to bundled artwork. */
final class Appearance
{
    /**
     * Artwork and selection state, in checkout order.
     *
     * @param array<int,array<string,mixed>>|null $assets Accepted assets from a specific successful check.
     * @return array<string,array{src:string,accepted:bool,chosen:bool}>
     */
    public static function coins(?array $assets = null) : array
    {
        $accepted = array();
        foreach ($assets ?? (new Repository())->get()['payment_assets'] as $asset) {
            $mark = \strtolower($asset['symbol']);
            $accepted[] = 'usdt0' === $mark ? 'usdt' : $mark;
        }
        $saved = give_get_option('tlypay_givewp_marks', '');
        $chosen = '' === $saved ? $accepted : \explode(',', (string) $saved);
        $catalog = array('usdt', 'usdc', 'dai', 'eth', 'btc', 'bnb', 'pol', 'trx', 'ltc');
        $coins = array();
        foreach (\array_unique(\array_merge($catalog, $accepted, $chosen)) as $mark) {
            if (!\preg_match('/^[a-z0-9_]{1,32}$/D', $mark)) {
                continue;
            }
            $file = \is_file(\dirname(__DIR__, 2) . '/assets/images/coins/' . $mark . '.svg') ? $mark : 'coin';
            $coins[$mark] = array('src' => plugins_url('assets/images/coins/' . $file . '.svg', TLYPAY_GIVEWP_FILE), 'accepted' => \in_array($mark, $accepted, \true), 'chosen' => \in_array($mark, $chosen, \true));
        }
        return $coins;
    }
    /**
     * The sentence that names the coins under the title. It always agrees with the icons: the labels
     * of the icons shown, or of the coins the Store accepts while no icon is chosen, and the generic
     * sentence while the Store accepts none either.
     */
    public static function names_text() : string
    {
        $coins = self::coins();
        $labels = \array_map('strtoupper', \array_keys(\array_filter($coins, static fn(array $coin): bool => $coin['chosen'])));
        if (array() === $labels) {
            $labels = \array_map('strtoupper', \array_keys(\array_filter($coins, static fn(array $coin): bool => $coin['accepted'])));
        }
        return array() === $labels ? self::names_fallback() : wp_sprintf(self::names_pattern(), $labels);
    }
    /** The translated `wp_sprintf()` pattern of the coin names sentence; the settings preview fills it too. */
    public static function names_pattern() : string
    {
        /* translators: %l: list of coin symbols, for example "USDT, USDC, and DAI". */
        return __('Pay with %l.', 'tly-pay-for-givewp');
    }
    /** The coin names sentence while neither an icon is chosen nor a coin accepted. */
    public static function names_fallback() : string
    {
        return __('Pay with crypto using TLY Pay.', 'tly-pay-for-givewp');
    }
    /**
     * Display the selected icons and optional names in the form or settings preview.
     */
    public static function render() : void
    {
        echo '<div class="tlypay-givewp-method">';
        echo '<span class="tlypay-givewp-coins">';
        foreach (self::coins() as $mark => $coin) {
            if ($coin['chosen']) {
                echo '<img width="24" height="24" alt="' . esc_attr(\strtoupper($mark)) . '" src="' . esc_url($coin['src']) . '"> ';
            }
        }
        echo '</span>';
        if ('on' === give_get_option('tlypay_givewp_names')) {
            echo '<small>' . esc_html(self::names_text()) . '</small>';
        }
        echo '</div>';
    }
}

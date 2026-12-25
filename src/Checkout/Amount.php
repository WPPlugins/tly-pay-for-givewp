<?php

/**
 * Exact conversion of the final GiveWP order total.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Checkout;

use TlyPay\GiveWp\Vendor\Brick\Math\BigDecimal;
use TlyPay\GiveWp\Vendor\Brick\Math\Exception\MathException;
use TlyPay\GiveWp\Api\Error;
/**
 * Uses the verified Store precision without rounding or floating point.
 */
final class Amount
{
    private const MAX_RAW_DIGITS = 78;
    /**
     * Converts a positive decimal string to canonical minor units.
     *
     * @param mixed $total Final GiveWP total, required to be a decimal string.
     * @param int   $decimals Verified Store source precision.
     * @throws Error When the amount cannot be represented exactly.
     */
    public static function to_raw(mixed $total, int $decimals) : string
    {
        if (!\is_string($total) || $decimals < 0 || $decimals > self::MAX_RAW_DIGITS || 1 !== \preg_match('/\\A[0-9]+(?:\\.[0-9]+)?\\z/D', $total)) {
            throw new Error('invalid_amount', \false);
        }
        try {
            $amount = BigDecimal::of($total)->withPointMovedRight($decimals)->toBigInteger();
        } catch (MathException $err) {
            throw new Error('invalid_amount', \false);
        }
        if (!$amount->isPositive() || \strlen((string) $amount) > self::MAX_RAW_DIGITS) {
            throw new Error('invalid_amount', \false);
        }
        return (string) $amount;
    }
    /**
     * Renders canonical minor units as the decimal string the merchant recognizes, without rounding.
     *
     * @param string $raw      Canonical minor units.
     * @param int    $decimals Source precision.
     */
    public static function format_raw(string $raw, int $decimals) : string
    {
        if ($decimals <= 0 || 1 !== \preg_match('/\\A[0-9]+\\z/D', $raw)) {
            return $raw;
        }
        $padded = \str_pad($raw, $decimals + 1, '0', \STR_PAD_LEFT);
        return \substr($padded, 0, -$decimals) . '.' . \substr($padded, -$decimals);
    }
}

<?php

/**
 * Configuration validation failure.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Config;

use RuntimeException;
use TlyPay\GiveWp\Api\Error as ApiError;
/**
 * Contains a stable non-sensitive code for administrator feedback.
 */
final class ValidationError extends RuntimeException
{
    /**
     * Creates a validation error from a stable feedback code.
     *
     * @param string   $public_code      Stable non-sensitive feedback code.
     * @param bool     $retryable        Whether the same check may succeed later without any change.
     * @param int|null $retry_after_secs Server-requested wait before the next attempt, when announced.
     */
    public function __construct(public readonly string $public_code, public readonly bool $retryable = \false, public readonly ?int $retry_after_secs = null)
    {
        parent::__construct($public_code);
    }
    /**
     * Wraps an API failure, keeping its retry classification.
     *
     * @param ApiError    $err  API failure.
     * @param string|null $code Replacement feedback code, when the context gives a more specific one.
     */
    public static function from_api(ApiError $err, ?string $code = null) : self
    {
        return new self($code ?? $err->public_code, $err->retryable, $err->retry_after_secs);
    }
}

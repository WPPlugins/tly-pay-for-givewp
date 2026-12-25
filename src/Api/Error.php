<?php

/**
 * Public API error classification.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Api;

use RuntimeException;
/**
 * Carries only a public error code and retry classification.
 */
final class Error extends RuntimeException
{
    /**
     * Creates a sanitized Public API error.
     *
     * @param string   $public_code Stable non-sensitive error code.
     * @param bool     $retryable   Whether the operation may be retried.
     * @param int|null $http_status HTTP response status, when available.
     * @param int|null $retry_after_secs Server-requested wait before the next attempt, when announced.
     * @param string   $msg         Generic message without response data.
     */
    public function __construct(public readonly string $public_code, public readonly bool $retryable, public readonly ?int $http_status = null, public readonly ?int $retry_after_secs = null, string $msg = 'TLY Pay request failed.')
    {
        parent::__construct($msg);
    }
}

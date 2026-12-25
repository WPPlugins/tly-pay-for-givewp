<?php

/**
 * REST response whose body bytes are fixed in advance.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Webhook;

/**
 * A signed answer covers its exact body. The controller's `rest_pre_serve_request` filter prints
 * `raw_body` unchanged instead of letting other filters or encoding options re-encode the data; the
 * data holds the same values for any code that reads the response object.
 */
final class ExactResponse extends \WP_REST_Response
{
    /**
     * Creates the response.
     *
     * @param string                $raw_body Exact JSON body.
     * @param int                   $status   HTTP status.
     * @param array<string, string> $headers  Response headers.
     */
    public function __construct(public readonly string $raw_body, int $status, array $headers)
    {
        parent::__construct(\json_decode($raw_body, \true), $status, $headers);
    }
}

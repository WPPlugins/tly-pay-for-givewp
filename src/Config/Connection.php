<?php

/**
 * Active connection normalization and Secret replacement rules.
 *
 * @package TlyPay\GiveWp
 */
declare (strict_types=1);
namespace TlyPay\GiveWp\Config;

/**
 * Deterministic connection helpers without WordPress I/O.
 */
final class Connection
{
    public const ENVIRONMENT = 'live';
    /**
     * Returns the empty persisted connection shape.
     *
     * @return array<string, mixed>
     */
    public static function empty() : array
    {
        // Existing option keys retain the verified connection identity across plugin upgrades.
        return array(
            'api_key' => '',
            'endpoint_ref' => '',
            'webhook_secret' => '',
            'pending_webhook_secret' => '',
            'store_ref' => '',
            'environment' => '',
            'display_name' => '',
            'primary_source_kind' => '',
            'primary_source_ref' => '',
            'primary_source_decimals' => null,
            'merchant_site_registrable_domain' => '',
            'store_status' => '',
            'validated_at' => 0,
            'last_err' => '',
            'webhook_ready' => \false,
            'ready' => \false,
            'payments_ready' => \false,
            // Assets customers can pay with now, as `GET /v1/store` reports them: symbol, name and networks.
            'payment_assets' => array(),
        );
    }
    /**
     * Normalizes a stored connection and drops unknown fields.
     *
     * @param mixed $value Stored value.
     * @return array<string, mixed>
     */
    public static function normalize(mixed $value) : array
    {
        $connection = self::empty();
        if (!\is_array($value)) {
            return $connection;
        }
        foreach ($connection as $key => $default) {
            if (!\array_key_exists($key, $value)) {
                continue;
            }
            if (\is_array($default)) {
                $connection[$key] = self::normalize_payment_assets($value[$key]) ?? array();
            } elseif (\is_bool($default)) {
                $connection[$key] = \true === $value[$key];
            } elseif (\is_int($default)) {
                $connection[$key] = \is_int($value[$key]) ? $value[$key] : 0;
            } elseif (null === $default) {
                $connection[$key] = \is_int($value[$key]) ? $value[$key] : null;
            } else {
                $connection[$key] = \is_string($value[$key]) ? $value[$key] : '';
            }
        }
        return $connection;
    }
    /**
     * Returns the exact `payment_assets` list of the Store Contract, or null when its shape is wrong.
     *
     * Every entry needs a non-empty `symbol`, a `name` and a `networks` list of strings; unknown keys
     * are dropped. An empty list is valid and means no asset is payable yet.
     *
     * @param mixed $value Decoded `payment_assets` value.
     * @return list<array{symbol: string, name: string, networks: list<string>}>|null
     */
    public static function normalize_payment_assets(mixed $value) : ?array
    {
        if (!\is_array($value) || !\array_is_list($value)) {
            return null;
        }
        $assets = array();
        foreach ($value as $asset) {
            if (!\is_array($asset) || !\is_string($asset['symbol'] ?? null) || '' === $asset['symbol'] || !\is_string($asset['name'] ?? null) || !\is_array($asset['networks'] ?? null) || !\array_is_list($asset['networks'])) {
                return null;
            }
            foreach ($asset['networks'] as $network) {
                if (!\is_string($network)) {
                    return null;
                }
            }
            $assets[] = array('symbol' => $asset['symbol'], 'name' => $asset['name'], 'networks' => $asset['networks']);
        }
        return $assets;
    }
    /**
     * Uses replacement semantics: blank input preserves the stored Secret.
     *
     * @param string $stored Existing Secret.
     * @param string $input  Replacement input.
     */
    public static function replace_secret(string $stored, string $input) : string
    {
        $replacement = \trim($input);
        return '' === $replacement ? $stored : $replacement;
    }
    /**
     * Returns a browser-safe projection without Secret values.
     *
     * @param array<string, mixed> $connection Persisted connection.
     * @return array<string, mixed>
     */
    public static function public_view(array $connection) : array
    {
        $connection = self::normalize($connection);
        return array('api_key_configured' => '' !== $connection['api_key'], 'endpoint_configured' => '' !== $connection['endpoint_ref'], 'webhook_secret_configured' => '' !== $connection['webhook_secret'], 'pending_secret_configured' => '' !== $connection['pending_webhook_secret'], 'display_name' => $connection['display_name'], 'environment' => $connection['environment'], 'primary_source_ref' => $connection['primary_source_ref'], 'merchant_domain' => $connection['merchant_site_registrable_domain'], 'validated_at' => $connection['validated_at'], 'ready' => $connection['ready'], 'payments_ready' => $connection['payments_ready'], 'payment_assets' => $connection['payment_assets']);
    }
}

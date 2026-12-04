<?php

namespace Cencori;

/**
 * Public catalog: Cencori's models and providers, with logos. No key needed.
 *
 * This is the marketing catalog (display pricing, no per-project availability),
 * for showing Cencori's model shelf inside your product. For what your project
 * can call, use $cencori->models->list().
 *
 * @example
 * $models = Catalog::models(['type' => 'chat', 'capability' => ['vision']]);
 * $logo = Catalog::providerLogoUrl('anthropic');
 */
final class Catalog
{
    public const DEFAULT_BASE_URL = 'https://cencori.com';

    /** Filters: provider, type, search, capability (a string or a list). */
    public static function models(array $filters = [], string $baseUrl = self::DEFAULT_BASE_URL): array
    {
        $parts = [];
        foreach (['provider', 'type', 'search'] as $key) {
            if (!empty($filters[$key])) {
                $parts[] = $key . '=' . rawurlencode((string) $filters[$key]);
            }
        }
        foreach ((array) ($filters['capability'] ?? []) as $capability) {
            $parts[] = 'capability=' . rawurlencode((string) $capability);
        }
        return self::get(rtrim($baseUrl, '/') . '/api/models' . ($parts ? '?' . implode('&', $parts) : ''));
    }

    public static function providers(string $baseUrl = self::DEFAULT_BASE_URL): array
    {
        return self::get(rtrim($baseUrl, '/') . '/api/providers');
    }

    /** A provider's logo, ready for an <img src>. */
    public static function providerLogoUrl(string $providerId, string $baseUrl = self::DEFAULT_BASE_URL): string
    {
        return rtrim($baseUrl, '/') . '/api/providers/' . rawurlencode($providerId) . '/logo';
    }

    private static function get(string $url): array
    {
        $response = (new \GuzzleHttp\Client(['timeout' => 30, 'http_errors' => false]))->request('GET', $url);
        $body = (string) $response->getBody();
        if ($response->getStatusCode() >= 300) {
            throw new Errors\CencoriError("Catalog request failed ({$response->getStatusCode()} {$url}): " . substr($body, 0, 200), $response->getStatusCode());
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new Errors\CencoriError('Invalid catalog response');
        }
        return $data;
    }
}

<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Shared request helpers for the Embedded Agents services. */
trait Requests
{
    private function call(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $headers = $idempotencyKey !== null && $idempotencyKey !== '' ? ['Idempotency-Key' => $idempotencyKey] : null;
        return $this->client->request($path, $method, $body, $headers);
    }

    private static function seg(string $value): string
    {
        return rawurlencode($value);
    }

    /** "?k=v&..." from values, leaving out nulls and empty strings. */
    private static function qs(array $values): string
    {
        $values = array_filter($values, fn ($v) => $v !== null && $v !== '');
        $values = array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $values);
        return $values ? '?' . http_build_query($values, '', '&', PHP_QUERY_RFC3986) : '';
    }
}

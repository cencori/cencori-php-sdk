<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Your own model provider keys. */
class ProviderConnectionsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Add a provider connection. */
    public function create(string $name, string $provider, array $fields = [], ?string $idempotencyKey = null): array
    {
        return $this->call('POST', '/v1/provider-connections', ['name' => $name, 'provider' => $provider] + $fields, $idempotencyKey);
    }

    /** List provider connections. */
    public function list(): array
    {
        return $this->call('GET', '/v1/provider-connections');
    }

    /** Check credentials without saving them. */
    public function validate(string $provider, array $fields = []): array
    {
        return $this->call('POST', '/v1/provider-connections/validate', ['provider' => $provider] + $fields);
    }

    /** Test a saved connection. */
    public function test(string $connectionId): array
    {
        return $this->call('POST', '/v1/provider-connections/' . self::seg($connectionId) . '/test', []);
    }

    /** Preview which models a connection would add. */
    public function previewSync(string $connectionId): array
    {
        return $this->call('POST', '/v1/provider-connections/' . self::seg($connectionId) . '/model-syncs', []);
    }

    /** Get a model sync. */
    public function getSync(string $connectionId, string $syncId): array
    {
        return $this->call('GET', '/v1/provider-connections/' . self::seg($connectionId) . '/model-syncs/' . self::seg($syncId));
    }

    /** Apply a previewed model sync. */
    public function applySync(string $connectionId, string $syncId, ?string $idempotencyKey = null): array
    {
        return $this->call('POST', '/v1/provider-connections/' . self::seg($connectionId) . '/model-syncs/' . self::seg($syncId) . '/apply', [], $idempotencyKey);
    }
}

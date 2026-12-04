<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Your customers (tenants) and their users. */
class TenantsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Create a tenant. */
    public function create(string $externalId, string $name, array $fields = [], ?string $idempotencyKey = null): array
    {
        return $this->call('POST', '/v1/tenants', ['external_id' => $externalId, 'name' => $name] + $fields, $idempotencyKey);
    }

    /** List tenants. */
    public function list(int $limit = 20, ?string $cursor = null, ?string $status = null): array
    {
        return $this->call('GET', '/v1/tenants' . self::qs(['limit' => $limit, 'cursor' => $cursor, 'status' => $status]));
    }

    /** Get a tenant. */
    public function get(string $tenantId): array
    {
        return $this->call('GET', '/v1/tenants/' . self::seg($tenantId));
    }

    /** Delete a tenant. */
    public function delete(string $tenantId): array
    {
        return $this->call('DELETE', '/v1/tenants/' . self::seg($tenantId));
    }

    /** Create or replace a tenant's user. */
    public function upsertUser(string $tenantId, string $externalUserId, array $fields = []): array
    {
        return $this->call('PUT', '/v1/tenants/' . self::seg($tenantId) . '/users/' . self::seg($externalUserId), $fields ?: null);
    }

    /** Get a tenant's user. */
    public function getUser(string $tenantId, string $externalUserId): array
    {
        return $this->call('GET', '/v1/tenants/' . self::seg($tenantId) . '/users/' . self::seg($externalUserId));
    }

    /** Update some of a tenant's user's fields. */
    public function patchUser(string $tenantId, string $externalUserId, array $fields): array
    {
        return $this->call('PATCH', '/v1/tenants/' . self::seg($tenantId) . '/users/' . self::seg($externalUserId), $fields);
    }
}

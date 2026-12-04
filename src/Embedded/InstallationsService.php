<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Agents installed for tenants. */
class InstallationsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Install an agent for a tenant. */
    public function create(string $tenantId, string $agentId, array $fields = []): array
    {
        return $this->call('POST', '/v1/agent-installations', ['tenant_id' => $tenantId, 'agent_id' => $agentId] + $fields);
    }

    /** List installations. */
    public function list(?string $tenantId = null, ?string $agentId = null, ?int $limit = null, ?string $cursor = null): array
    {
        return $this->call('GET', '/v1/agent-installations' . self::qs(['tenant_id' => $tenantId, 'agent_id' => $agentId, 'limit' => $limit, 'cursor' => $cursor]));
    }

    /** Get an installation. */
    public function get(string $installationId): array
    {
        return $this->call('GET', '/v1/agent-installations/' . self::seg($installationId));
    }

    /** Move to a version (default: the latest published). */
    public function upgrade(string $installationId, ?string $version = null): array
    {
        return $this->call('POST', '/v1/agent-installations/' . self::seg($installationId) . '/upgrade', $version !== null ? ['version' => $version] : []);
    }

    /** Move back to the previous version. */
    public function rollback(string $installationId): array
    {
        return $this->call('POST', '/v1/agent-installations/' . self::seg($installationId) . '/rollback', []);
    }
}

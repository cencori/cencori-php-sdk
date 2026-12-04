<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Public agents. */
class MarketplaceService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** List public agents. */
    public function list(?int $limit = null, ?string $cursor = null): array
    {
        return $this->call('GET', '/v1/marketplace/agents' . self::qs(['limit' => $limit, 'cursor' => $cursor]));
    }

    /** A public agent version. */
    public function get(string $versionId): array
    {
        return $this->call('GET', '/v1/marketplace/agents/' . self::seg($versionId));
    }

    /** Install a public agent for a tenant. */
    public function install(string $versionId, string $tenantId, array $fields = []): array
    {
        return $this->call('POST', '/v1/marketplace/installations', ['version_id' => $versionId, 'tenant_id' => $tenantId] + $fields);
    }
}

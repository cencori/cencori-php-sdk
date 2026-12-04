<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Short-lived tokens for your end users' browsers. */
class ClientTokensService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Mint a 15-minute token for one of a tenant's users (secret key only). */
    public function mint(string $tenantId, string $externalUserId, array $fields = []): array
    {
        return $this->call('POST', '/v1/client-tokens', ['tenant_id' => $tenantId, 'external_user_id' => $externalUserId] + $fields);
    }
}

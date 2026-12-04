<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Your end users (secret key). */
class EndUsersService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** List end users. */
    public function list(int $limit = 20): array
    {
        return $this->call('GET', '/v1/end-users' . self::qs(['limit' => $limit]));
    }

    /** Create or update an end user by external id. */
    public function upsert(string $externalId, array $fields = []): array
    {
        return $this->call('POST', '/v1/end-users', ['external_id' => $externalId] + $fields);
    }
}

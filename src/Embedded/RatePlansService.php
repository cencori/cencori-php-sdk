<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Rate plans (secret key). */
class RatePlansService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** List rate plans. */
    public function list(): array
    {
        return $this->call('GET', '/v1/rate-plans');
    }

    /** Create a rate plan. */
    public function create(string $name, array $fields = []): array
    {
        return $this->call('POST', '/v1/rate-plans', ['name' => $name] + $fields);
    }
}

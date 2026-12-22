<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Usage by tenant, agent and installation. */
class UsageService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Usage grouped by tenant, agent and installation. Filters: tenant_id, agent_id, installation_id, model, since, until. */
    public function summary(int $days = 30, array $filters = []): array
    {
        return $this->call('GET', '/v1/usage' . self::qs(['days' => $days] + $filters));
    }

    /** Attributed request rows, a page at a time. */
    public function events(int $days = 30, int $limit = 20, ?string $cursor = null, array $filters = []): array
    {
        return $this->call('GET', '/v1/usage/events' . self::qs(['days' => $days, 'limit' => $limit, 'cursor' => $cursor] + $filters));
    }
    /** Usage as invoice-ready CSV text. Filters: tenant_id, agent_id. */
    public function exportCsv(int $days = 30, array $filters = []): string
    {
        $url = $this->client->getBaseUrl() . '/v1/usage/export' . self::qs(['format' => 'csv', 'days' => $days] + $filters);
        $response = $this->client->getHttpClient()->request('GET', $url, [
            'headers' => ['Cencori-Api-Key' => $this->client->getApiKey()] + $this->client->getHeaders(),
            'http_errors' => false,
        ]);
        if ($response->getStatusCode() >= 300) {
            $data = json_decode((string) $response->getBody(), true);
            [$message] = is_array($data) ? Cencori::errorMessage($data) : [null];
            throw new \Cencori\Errors\CencoriError($message ?? 'Usage export failed', $response->getStatusCode());
        }
        return (string) $response->getBody();
    }
}

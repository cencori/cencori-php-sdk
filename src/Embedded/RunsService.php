<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Agent runs: start, follow, cancel, delegate. */
class RunsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Start a run, e.g. ['mode' => 'background', 'input' => [...]]. */
    public function create(string $agentId, array $payload, ?string $idempotencyKey = null): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/runs', $payload, $idempotencyKey);
    }

    /** Get a run. */
    public function get(string $runId): array
    {
        return $this->call('GET', '/v1/runs/' . self::seg($runId));
    }

    /** One agent's runs, a page at a time. */
    public function history(string $agentId, ?int $limit = null, ?string $cursor = null): array
    {
        return $this->call('GET', '/v1/agents/' . self::seg($agentId) . '/runs' . self::qs(['limit' => $limit, 'cursor' => $cursor]));
    }

    /** A run's durable event log. */
    public function events(string $runId, ?string $after = null, int $limit = 50): array
    {
        return $this->call('GET', '/v1/runs/' . self::seg($runId) . '/events' . self::qs(['limit' => $limit, 'after' => $after]));
    }

    /** Cancel a run and its child runs. */
    public function cancel(string $runId): array
    {
        return $this->call('POST', '/v1/runs/' . self::seg($runId) . '/cancel', []);
    }

    /** Hand one bounded task to an allowed subagent version. */
    public function delegate(string $runId, string $agentVersionId, array $input = [], ?string $installationId = null, ?string $idempotencyKey = null): array
    {
        $body = ['agent_version_id' => $agentVersionId, 'input' => $input ?: new \stdClass()];
        if ($installationId !== null) {
            $body['installation_id'] = $installationId;
        }
        return $this->call('POST', '/v1/runs/' . self::seg($runId) . '/delegate', $body, $idempotencyKey);
    }
}

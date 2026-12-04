<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** An agent's versions, through review and publishing. */
class AgentVersionsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Draft a version. */
    public function create(string $agentId, string $version, array $fields = []): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions', ['version' => $version] + $fields);
    }

    /** List versions. */
    public function list(string $agentId, ?string $status = null): array
    {
        return $this->call('GET', '/v1/agents/' . self::seg($agentId) . '/versions' . self::qs(['status' => $status]));
    }

    /** Get a version. */
    public function get(string $agentId, string $version): array
    {
        return $this->call('GET', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version));
    }

    /** Check a version is complete. */
    public function validate(string $agentId, string $version): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version) . '/validate', []);
    }

    /** Sandboxed test; stores the evidence. */
    public function test(string $agentId, string $version, ?string $input = null, ?array $testConnectionIds = null): array
    {
        $body = [];
        if ($input !== null) {
            $body['input'] = $input;
        }
        if ($testConnectionIds !== null) {
            $body['test_connection_ids'] = $testConnectionIds;
        }
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version) . '/test', $body);
    }

    /** Submit for review. */
    public function submit(string $agentId, string $version): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version) . '/submit', []);
    }

    /** Record a review decision ('approve' or 'reject'). */
    public function review(string $agentId, string $version, string $decision, array $fields = []): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version) . '/review', ['decision' => $decision] + $fields);
    }

    /** Publish an approved version. */
    public function publish(string $agentId, string $version): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version) . '/publish', []);
    }

    /** Deprecate a version. */
    public function deprecate(string $agentId, string $version): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version) . '/deprecate', []);
    }

    /** Retire a version. */
    public function retire(string $agentId, string $version): array
    {
        return $this->call('POST', '/v1/agents/' . self::seg($agentId) . '/versions/' . self::seg($version) . '/retire', []);
    }

    /** Published agents (default: public and unlisted). */
    public function catalog(?string $visibility = null): array
    {
        return $this->call('GET', '/v1/agent-catalog' . self::qs(['visibility' => $visibility]));
    }
}

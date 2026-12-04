<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Approval-gated actions. */
class ActionsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Create an action that waits for approval. */
    public function create(string $tool, array $arguments = [], array $fields = [], ?string $idempotencyKey = null): array
    {
        return $this->call('POST', '/v1/actions', ['tool' => $tool, 'arguments' => $arguments ?: new \stdClass()] + $fields, $idempotencyKey);
    }

    /** Get an action. */
    public function get(string $actionId): array
    {
        return $this->call('GET', '/v1/actions/' . self::seg($actionId));
    }

    /** Approve an action. */
    public function approve(string $actionId, ?string $approvedBy = null): array
    {
        return $this->call('POST', '/v1/actions/' . self::seg($actionId) . '/approve', $approvedBy !== null ? ['approved_by' => $approvedBy] : []);
    }

    /** Reject an action. */
    public function reject(string $actionId, ?string $reason = null): array
    {
        return $this->call('POST', '/v1/actions/' . self::seg($actionId) . '/reject', $reason !== null ? ['reason' => $reason] : []);
    }
}

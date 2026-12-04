<?php

namespace Cencori\Agents;

/**
 * Cencori refused or failed a request, or the turn failed (a project policy
 * blocked it, the provider errored, credits ran out...).
 */
class CencoriRunError extends AgentsError
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $sessionId = null,
    ) {
        parent::__construct($message);
    }
}

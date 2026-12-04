<?php

namespace Cencori\Agents;

/** The run used up maxTurns model calls without a final answer. */
class MaxTurnsExceededError extends AgentsError
{
    public function __construct(public readonly int $maxTurns, public readonly string $sessionId)
    {
        parent::__construct("The run exceeded maxTurns ({$maxTurns}) without a final answer. Raise maxTurns or check for a tool loop.");
    }
}

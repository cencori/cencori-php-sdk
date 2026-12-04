<?php

namespace Cencori\Agents;

/** What tools, guardrails and instruction functions receive during a run. */
final class RunContext
{
    /**
     * @param mixed $context Your own value from the 'context' option. It never leaves your process.
     * @param string $sessionId The Cencori session. Empty in input guardrails and instructions of a new run.
     * @param string $agentName The agent currently answering.
     * @param ToolResult[] $toolResults What each tool returned in this run so far (read it in output guardrails).
     * @internal $options
     */
    public function __construct(
        public readonly mixed $context,
        public readonly string $sessionId,
        public readonly string $agentName,
        public readonly array $toolResults = [],
        public readonly array $options = [],
    ) {
    }
}

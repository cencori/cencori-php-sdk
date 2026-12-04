<?php

namespace Cencori\Agents;

/** How a run ended. */
final class RunResult
{
    /**
     * @param mixed $finalOutput The answer: text, or with outputSchema the decoded JSON. Null while interrupted.
     * @param string $sessionId Pass it as 'sessionId' to continue the conversation.
     * @param Agent $lastAgent The agent that gave the final answer (after any handoffs).
     * @param ToolApprovalItem[] $interruptions Tool calls waiting for approval; empty when the run finished.
     * @param RunState|null $state Set when interrupted: approve or reject, then Runner::run($agent, $state).
     * @param array[] $newItems Messages, tool calls and handoffs, in order: ['type' => 'message'|'tool_call'|'tool_output'|'handoff'|'widget', ...].
     * @param array $usage inputTokens, outputTokens, totalTokens.
     * @param array[] $steps Each model call: agentName, model, provider, usedFallback, usage, costUsd, providerCostUsd.
     * @param bool $withHuman A person is handling the conversation; the message was kept for them.
     */
    public function __construct(
        public readonly mixed $finalOutput,
        public readonly string $sessionId,
        public readonly Agent $lastAgent,
        public readonly array $interruptions = [],
        public readonly ?RunState $state = null,
        public readonly array $newItems = [],
        public readonly array $usage = ['inputTokens' => 0, 'outputTokens' => 0, 'totalTokens' => 0],
        public readonly array $steps = [],
        public readonly bool $withHuman = false,
    ) {
    }
}

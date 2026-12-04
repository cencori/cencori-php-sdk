<?php

namespace Cencori\Agents;

/** A tool call waiting for a human. Approve or reject it on $result->state, then Runner::run($agent, $state). */
final class ToolApprovalItem
{
    public function __construct(
        public readonly string $callId,
        public readonly string $toolName,
        /** The model's arguments, as JSON text. */
        public readonly string $arguments,
        public readonly string $agentName,
    ) {
    }
}

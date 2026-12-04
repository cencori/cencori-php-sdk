<?php

namespace Cencori\Agents;

/** One finished tool call: what the model asked for and what the tool gave back. */
final class ToolResult
{
    public function __construct(
        public readonly string $callId,
        public readonly string $toolName,
        /** The model's arguments, as JSON text. */
        public readonly string $arguments,
        /** What the model was given back. */
        public readonly string $output,
        public readonly string $agentName,
    ) {
    }
}

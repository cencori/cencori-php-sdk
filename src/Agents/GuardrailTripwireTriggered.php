<?php

namespace Cencori\Agents;

/** A guardrail stopped the run. */
class GuardrailTripwireTriggered extends AgentsError
{
    public function __construct(
        public readonly string $kind,
        public readonly string $guardrail,
        public readonly mixed $outputInfo = null,
    ) {
        parent::__construct(ucfirst($kind) . " guardrail \"{$guardrail}\" tripped.");
    }
}

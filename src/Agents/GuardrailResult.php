<?php

namespace Cencori\Agents;

/** A guardrail's verdict. A guardrail may also just return a bool. */
final class GuardrailResult
{
    public function __construct(public readonly bool $tripwireTriggered, public readonly mixed $outputInfo = null)
    {
    }
}

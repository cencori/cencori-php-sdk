<?php

namespace Cencori\Agents;

/**
 * A check on the user's input (before the first model call) or the final answer (before
 * the run returns it). execute is called as fn(RunContext $rc, Agent $agent, mixed $value)
 * and returns a GuardrailResult or a bool; true stops the run.
 */
final class Guardrail
{
    /** @param callable(RunContext, Agent, mixed): (GuardrailResult|bool) $execute */
    public function __construct(public readonly string $name, private $execute)
    {
    }

    public function check(RunContext $rc, Agent $agent, mixed $value): GuardrailResult
    {
        $verdict = ($this->execute)($rc, $agent, $value);
        return $verdict instanceof GuardrailResult ? $verdict : new GuardrailResult((bool) $verdict);
    }
}

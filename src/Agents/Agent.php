<?php

namespace Cencori\Agents;

/**
 * An agent: a model, instructions and tools. It holds no state; Runner::run() drives it
 * in a Cencori session.
 *
 * @example
 * $support = new Agent(
 *     name: 'Support',
 *     instructions: 'Answer order questions. Be brief.',
 *     model: 'claude-sonnet-4-5',
 *     tools: [$getOrder],
 * );
 */
final class Agent
{
    /** The model an agent uses when none is given: GPT OSS 120B on Cerebras, chosen for speed. */
    public const DEFAULT_MODEL = 'gpt-oss-120b';

    /**
     * @param string $name Shown in traces; makes handoff tool names (transfer_to_<name>).
     * @param string|\Closure|null $instructions The system prompt, or fn(RunContext): string for per-run instructions.
     * @param string $model Any model in the Cencori catalog.
     * @param Tool[] $tools
     * @param Agent[] $handoffs Agents this one can hand the conversation to.
     * @param string|null $handoffDescription Tells other agents when to hand off to this one.
     * @param array|null $outputSchema Structured final output: a JSON Schema; the final output is then the decoded JSON.
     * @param array $modelSettings temperature, maxTokens, reasoningEffort ('none'|'low'|'medium'|'high')
     * @param Guardrail[] $inputGuardrails
     * @param Guardrail[] $outputGuardrails
     * @param bool $widgets Give the agent the built-in render_ui tool (cards, tables, charts, forms).
     * @param string|null $cencoriAgentId Run an agent stored in Cencori; see Agent::fromCencori().
     */
    public function __construct(
        public readonly string $name,
        public readonly string|\Closure|null $instructions = null,
        public readonly string $model = self::DEFAULT_MODEL,
        public readonly array $tools = [],
        public readonly array $handoffs = [],
        public readonly ?string $handoffDescription = null,
        public readonly ?array $outputSchema = null,
        public readonly array $modelSettings = [],
        public readonly array $inputGuardrails = [],
        public readonly array $outputGuardrails = [],
        public readonly bool $widgets = false,
        public readonly ?string $cencoriAgentId = null,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('An agent needs a name.');
        }
        $seen = [];
        foreach ([...array_map(fn (Tool $t) => $t->name, $tools), ...array_map(fn (Agent $a) => self::handoffToolName($a), $handoffs)] as $toolName) {
            if (isset($seen[$toolName])) {
                throw new \InvalidArgumentException("Agent \"{$name}\" has two tools named \"{$toolName}\".");
            }
            $seen[$toolName] = true;
        }
    }

    /** An agent stored in Cencori, run by id: its model, instructions and stored tools come from Cencori. */
    public static function fromCencori(string $agentId, array $tools = [], string $name = 'Agent'): self
    {
        return new self(name: $name, tools: $tools, cencoriAgentId: $agentId);
    }

    /** The tool name a handoff to $agent goes by. */
    public static function handoffToolName(Agent $agent): string
    {
        return substr('transfer_to_' . self::toolSafe($agent->name), 0, 64);
    }

    public static function toolSafe(string $name): string
    {
        $safe = trim((string) preg_replace('/[^a-z0-9_-]+/', '_', strtolower($name)), '_');
        return $safe !== '' ? $safe : 'agent';
    }

    public function resolveInstructions(RunContext $rc): ?string
    {
        if ($this->instructions instanceof \Closure) {
            return (string) ($this->instructions)($rc);
        }
        return $this->instructions;
    }

    /**
     * Use this agent as a tool of another: it runs on its own (in its own session) and
     * returns its final answer, while the calling agent keeps the conversation.
     */
    public function asTool(?string $toolName = null, ?string $toolDescription = null): Tool
    {
        $agent = $this;
        return Tool::fromSchema(
            $toolName ?? substr(self::toolSafe($this->name), 0, 64),
            $toolDescription ?? $this->handoffDescription ?? "Ask the {$this->name} agent.",
            [
                'type' => 'object',
                'properties' => ['input' => ['type' => 'string', 'description' => "What to ask {$this->name}."]],
                'required' => ['input'],
                'additionalProperties' => false,
            ],
            function (array $args, RunContext $rc) use ($agent) {
                $options = $rc->options;
                $options['context'] = $rc->context;
                $options['metadata'] = ($options['metadata'] ?? []) + ['parent_session_id' => $rc->sessionId];
                unset($options['sessionId'], $options['onEvent'], $options['onToolEnd'], $options['memory']);
                return Runner::run($agent, (string) ($args['input'] ?? ''), $options)->finalOutput;
            },
        );
    }
}

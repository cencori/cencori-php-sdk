<?php

namespace Cencori\Agents;

use Psr\Http\Message\ResponseInterface;

/**
 * Runs agents: the loop between Cencori sessions and the tools in your process.
 *
 * @example
 * $result = Runner::run($support, 'Where is order 1042?');
 * echo $result->finalOutput;
 */
final class Runner
{
    public const DEFAULT_MAX_TURNS = 10;

    /** Same tag as the other SDKs: the console files these sessions under "SDK". */
    private const SDK_TAG = 'cencori/agents';

    private array $items = [];
    private array $steps = [];
    /** @var ToolResult[] */
    private array $toolResults = [];
    /** @var array<string, Agent> */
    private array $agents = [];
    private Transport $transport;

    private function __construct(private Agent $start, private array $options)
    {
        $this->collect($start);
        $this->transport = new Transport($options);
    }

    /**
     * Run an agent until it answers, running its tools in your process.
     *
     * @param string|array|RunState $input Text, messages (see Input), or a RunState to resume after approvals.
     * @param array $options
     *   - context: mixed — your value for tools, guardrails and instructions; stays in your process
     *   - sessionId: string — continue an earlier conversation ($result->sessionId)
     *   - maxTurns: int — most model calls this run may make (each tool round is one); default 10
     *   - memory: array — Cencori memory for a user: ['userId' => 'u_123']
     *   - user: string — your end user's id, for per-user quotas, billing and memory
     *   - metadata: array<string, string> — extra session metadata
     *   - onEvent: callable(array $event) — events as they happen (text_delta, tool_call, tool_output,
     *     handoff, agent_updated, widget, interruption, human_handoff, with_human)
     *   - onToolEnd: callable(ToolResult, RunContext) — each finished tool call, before its result goes back
     *   - apiKey, baseUrl, httpClient (a Guzzle ClientInterface)
     */
    public static function run(Agent $agent, string|array|RunState $input, array $options = []): RunResult
    {
        $options['maxTurns'] = (int) ($options['maxTurns'] ?? self::DEFAULT_MAX_TURNS);
        return (new self($agent, $options))->loop($input);
    }

    private function collect(Agent $agent): void
    {
        if (isset($this->agents[$agent->name])) {
            return;
        }
        $this->agents[$agent->name] = $agent;
        foreach ($agent->handoffs as $target) {
            $this->collect($target);
        }
    }

    private function emit(array $event): void
    {
        if (isset($this->options['onEvent'])) {
            ($this->options['onEvent'])($event);
        }
    }

    private function context(Agent $agent, string $sessionId): RunContext
    {
        return new RunContext($this->options['context'] ?? null, $sessionId, $agent->name, $this->toolResults, $this->options);
    }

    private static function wireTools(Agent $agent): array
    {
        $tools = [];
        foreach ($agent->tools as $tool) {
            $wired = ['type' => 'function', 'function' => ['name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->parameters]];
            // Only an unconditional approval is the server's to hold and record; a
            // conditional one is decided here, per call.
            if ($tool->needsApproval === true) {
                $wired['needsApproval'] = true;
            }
            $tools[] = $wired;
        }
        foreach ($agent->handoffs as $target) {
            $tools[] = ['type' => 'function', 'function' => [
                'name' => Agent::handoffToolName($target),
                'description' => $target->handoffDescription !== null
                    ? "Hand the conversation to {$target->name}: {$target->handoffDescription}"
                    : "Hand the conversation to the {$target->name} agent.",
                'parameters' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            ]];
        }
        return $tools;
    }

    private function nextFor(Agent $agent, string $sessionId): array
    {
        // A handoff replaces the session's instructions and model, which for a stored agent
        // live on Cencori: it can be called as a tool instead.
        if ($agent->cencoriAgentId !== null) {
            throw new AgentsError("\"{$agent->name}\" is stored in Cencori and can't be a handoff target yet. Use \$agent->asTool() instead.");
        }
        return [
            'instructions' => $agent->resolveInstructions($this->context($agent, $sessionId)) ?? '',
            'model' => $agent->model,
            'tools' => self::wireTools($agent),
            'metadata' => ['sdk' => self::SDK_TAG, 'agent' => $agent->name],
        ];
    }

    private static function addUsage(array $usage, mixed $raw): array
    {
        $u = is_array($raw) ? $raw : [];
        return [
            'inputTokens' => $usage['inputTokens'] + (int) ($u['input_tokens'] ?? 0),
            'outputTokens' => $usage['outputTokens'] + (int) ($u['output_tokens'] ?? 0),
            'totalTokens' => $usage['totalTokens'] + (int) ($u['total_tokens'] ?? 0),
        ];
    }

    private static function step(string $agentName, mixed $usage, mixed $trace): array
    {
        $t = is_array($trace) ? $trace : [];
        return [
            'agentName' => $agentName,
            'model' => is_string($t['model'] ?? null) ? $t['model'] : null,
            'provider' => is_string($t['provider'] ?? null) ? $t['provider'] : null,
            'usedFallback' => ($t['used_fallback'] ?? false) === true,
            'usage' => self::addUsage(['inputTokens' => 0, 'outputTokens' => 0, 'totalTokens' => 0], $usage),
            'costUsd' => (float) ($t['cost_usd'] ?? 0),
            'providerCostUsd' => (float) ($t['provider_cost_usd'] ?? 0),
        ];
    }

    private static function completedText(string $streamed, array $data): string
    {
        if ($streamed !== '') {
            return $streamed;
        }
        $out = $data['output'] ?? [];
        if (is_string($out['text'] ?? null)) {
            return $out['text'];
        }
        $text = '';
        foreach ((array) ($out['output'] ?? []) as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $c) {
                if (($c['type'] ?? null) === 'output_text' && is_string($c['text'] ?? null)) {
                    $text .= $c['text'];
                }
            }
        }
        return $text;
    }

    /** Read one turn's stream; returns ['kind' => 'completed'|'paused'|'with_human', ...]. */
    private function readTurn(ResponseInterface $response, string $agentName, string $sessionId): array
    {
        $text = '';
        foreach (Transport::events($response) as [$event, $data]) {
            switch ($event) {
                case 'output_text.delta':
                    $delta = is_string($data['delta'] ?? null) ? $data['delta'] : '';
                    if ($delta !== '') {
                        $text .= $delta;
                        $this->emit(['type' => 'text_delta', 'delta' => $delta, 'agentName' => $agentName]);
                    }
                    break;
                case 'tool_call.completed':
                    // render_ui runs on Cencori: a valid widget arrives as the call's output.
                    $out = $data['output'] ?? null;
                    if (($data['tool'] ?? null) === 'render_ui' && is_array($out) && ($out['ok'] ?? false) && isset($out['widget'], $out['widget_id'])) {
                        $callId = (string) ($data['action_id'] ?? '');
                        $this->items[] = ['type' => 'widget', 'agentName' => $agentName, 'callId' => $callId, 'widgetId' => $out['widget_id'], 'widget' => $out['widget']];
                        $this->emit(['type' => 'widget', 'callId' => $callId, 'widgetId' => $out['widget_id'], 'widget' => $out['widget'], 'agentName' => $agentName]);
                    }
                    break;
                case 'turn.paused':
                    if (is_array($data['actions'] ?? null)) {
                        $actions = $data['actions'];
                    } else {
                        $tool = (string) ($data['tool'] ?? '');
                        $args = $data['arguments'][$tool] ?? new \stdClass();
                        $actions = [['action_id' => (string) ($data['action_id'] ?? ''), 'tool' => $tool, 'arguments' => json_encode($args)]];
                    }
                    return ['kind' => 'paused', 'pause' => ['actionId' => (string) ($data['action_id'] ?? ''), 'actions' => $actions, 'text' => $text],
                        'usage' => $data['usage'] ?? null, 'trace' => $data['trace'] ?? null];
                case 'turn.completed':
                    return ['kind' => 'completed', 'text' => self::completedText($text, $data), 'usage' => $data['usage'] ?? null, 'trace' => $data['trace'] ?? null];
                case 'owner.handling':
                    return ['kind' => 'with_human'];
                case 'turn.failed':
                    throw new CencoriRunError((string) ($data['output']['error'] ?? 'The turn failed.'), errorCode: 'turn_failed', sessionId: $sessionId);
                case 'error':
                    $err = is_array($data['error'] ?? null) ? $data['error'] : $data;
                    throw new CencoriRunError((string) ($err['message'] ?? 'The turn failed.'), errorCode: $err['code'] ?? null, sessionId: $sessionId);
            }
        }
        throw new CencoriRunError('The turn ended without a result.', errorCode: 'stream_ended', sessionId: $sessionId);
    }

    private function loop(string|array|RunState $input): RunResult
    {
        $response = null;
        $pending = null;
        $resumed = null;
        if ($input instanceof RunState) {
            $resumed = $input;
            $agent = $this->agents[$input->agentName]
                ?? throw new AgentsError("The run state belongs to agent \"{$input->agentName}\", which isn't reachable from \"{$this->start->name}\".");
            $sessionId = $input->sessionId;
            $turnsUsed = $input->turnsUsed;
            $usage = $input->usage;
            $pending = $input->pending;
        } else {
            $agent = $this->start;
            $turnsUsed = 0;
            $usage = ['inputTokens' => 0, 'outputTokens' => 0, 'totalTokens' => 0];
            // A new run's session is created together with its first turn (one round trip).
            $sessionId = (string) ($this->options['sessionId'] ?? '');
            $rc = $this->context($agent, $sessionId);
            foreach ($agent->inputGuardrails as $guardrail) {
                $verdict = $guardrail->check($rc, $agent, Input::textOf($input));
                if ($verdict->tripwireTriggered) {
                    throw new GuardrailTripwireTriggered('input', $guardrail->name, $verdict->outputInfo);
                }
            }
            $this->emit(['type' => 'agent_updated', 'agent' => $agent]);
            $turnsUsed++;
            $first = ['input' => $input, 'model' => $agent->model, 'metadata' => ['sdk' => self::SDK_TAG, 'agent' => $agent->name]];
            $instructions = $agent->resolveInstructions($rc);
            if ($instructions !== null) {
                $first['instructions'] = $instructions;
            }
            if ($tools = self::wireTools($agent)) {
                $first['tools'] = $tools;
            }
            if ($agent->outputSchema !== null) {
                $first['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'final_output', 'schema' => $agent->outputSchema]];
            }
            $settings = $agent->modelSettings;
            if (isset($settings['temperature'])) {
                $first['temperature'] = $settings['temperature'];
            }
            if (isset($settings['maxTokens'])) {
                $first['max_output_tokens'] = $settings['maxTokens'];
            }
            if (isset($settings['reasoningEffort'])) {
                $first['reasoning_effort'] = $settings['reasoningEffort'];
            }
            foreach (['memory', 'user'] as $key) {
                if (!empty($this->options[$key])) {
                    $first[$key] = $this->options[$key];
                }
            }
            if ($agent->widgets) {
                $first['widgets'] = true;
            }
            if ($sessionId !== '') {
                $response = $this->transport->turn($sessionId, $first);
            } else {
                // The console counts a session as an Agents SDK one by this tag; the language is extra.
                $metadata = ($this->options['metadata'] ?? []);
                $metadata['sdk'] = self::SDK_TAG;
                $metadata['sdk_language'] = 'php';
                $metadata['agent'] = $this->start->name;
                [$sessionId, $response] = $this->transport->createSessionWithTurn($metadata, $first, $agent->cencoriAgentId);
            }
        }

        // By reference: the agent, session and usage change as the run goes.
        $result = function (mixed $final, array $interruptions = [], ?RunState $state = null, bool $withHuman = false) use (&$sessionId, &$agent, &$usage): RunResult {
            return new RunResult($final, $sessionId, $agent, $interruptions, $state, $this->items, $usage, $this->steps, $withHuman);
        };

        while (true) {
            if ($response !== null) {
                $outcome = $this->readTurn($response, $agent->name, $sessionId);
                $response = null;
                if ($outcome['kind'] === 'with_human') {
                    // A person is handling it: the message was kept for them.
                    $this->emit(['type' => 'with_human']);
                    return $result(null, withHuman: true);
                }
                $usage = self::addUsage($usage, $outcome['usage']);
                $this->steps[] = self::step($agent->name, $outcome['usage'], $outcome['trace']);
                if ($outcome['kind'] === 'completed') {
                    $final = $outcome['text'];
                    if ($agent->outputSchema !== null) {
                        $final = json_decode($outcome['text'], true);
                        if (json_last_error() !== JSON_ERROR_NONE) {
                            throw new CencoriRunError("{$agent->name} did not return valid JSON for its outputSchema.", errorCode: 'invalid_output', sessionId: $sessionId);
                        }
                    }
                    $this->items[] = ['type' => 'message', 'agentName' => $agent->name, 'text' => $outcome['text']];
                    $rc = $this->context($agent, $sessionId);
                    foreach ($agent->outputGuardrails as $guardrail) {
                        $verdict = $guardrail->check($rc, $agent, $final);
                        if ($verdict->tripwireTriggered) {
                            throw new GuardrailTripwireTriggered('output', $guardrail->name, $verdict->outputInfo);
                        }
                    }
                    return $result($final);
                }
                // Paused for tools. That round used tokens too: tool definitions are read on every round.
                $pending = $outcome['pause'];
                if ($pending['text'] !== '') {
                    $this->items[] = ['type' => 'message', 'agentName' => $agent->name, 'text' => $pending['text']];
                }
                foreach ($pending['actions'] as $action) {
                    $this->items[] = ['type' => 'tool_call', 'agentName' => $agent->name, 'callId' => $action['action_id'], 'toolName' => $action['tool'], 'arguments' => $action['arguments'] ?? ''];
                    $this->emit(['type' => 'tool_call', 'callId' => $action['action_id'], 'toolName' => $action['tool'], 'arguments' => $action['arguments'] ?? '', 'agentName' => $agent->name]);
                }
            }
            if ($pending === null) {
                throw new AgentsError('Nothing to continue.');
            }

            // Decide each paused call: run it, hand off, or wait for a human.
            $rc = $this->context($agent, $sessionId);
            $tools = [];
            foreach ($agent->tools as $tool) {
                $tools[$tool->name] = $tool;
            }
            $handoffs = [];
            foreach ($agent->handoffs as $target) {
                $handoffs[Agent::handoffToolName($target)] = $target;
            }
            $interruptions = [];
            foreach ($pending['actions'] as $action) {
                $callId = $action['action_id'];
                $arguments = $action['arguments'] ?? '';
                $decided = $resumed?->decision($callId);
                // A tool Cencori runs (an app connected to the agent) that someone has to
                // approve first: there is no local tool, only the decision.
                if (($action['runs_on'] ?? null) === 'cencori') {
                    if ($decided === null) {
                        $interruptions[] = new ToolApprovalItem($callId, $action['tool'], $arguments, $agent->name);
                    }
                    continue;
                }
                $tool = $tools[$action['tool']] ?? null;
                if ($tool === null || $decided !== null) {
                    continue;
                }
                if (($action['needs_approval'] ?? false) === true || $tool->needsApprovalFor($rc, $arguments, $callId)) {
                    $interruptions[] = new ToolApprovalItem($callId, $action['tool'], $arguments, $agent->name);
                }
            }
            if ($interruptions) {
                $state = new RunState($sessionId, $agent->name, $turnsUsed, $usage, $pending);
                $this->emit(['type' => 'interruption', 'interruptions' => $interruptions]);
                return $result(null, $interruptions, $state);
            }
            if ($turnsUsed >= $this->options['maxTurns']) {
                throw new MaxTurnsExceededError($this->options['maxTurns'], $sessionId);
            }

            $handoffTo = null;
            $toolResults = [];
            foreach ($pending['actions'] as $action) {
                $callId = $action['action_id'];
                $name = $action['tool'];
                $arguments = $action['arguments'] ?? '';
                if (isset($handoffs[$name])) {
                    $target = $handoffs[$name];
                    if ($handoffTo !== null && $handoffTo !== $target) {
                        $output = "Not transferred: the conversation already went to {$handoffTo->name}.";
                    } else {
                        $handoffTo = $target;
                        $output = "Transferred to {$target->name}. You are now {$target->name}; continue the conversation.";
                    }
                    $toolResults[] = ['action_id' => $callId, 'output' => $output];
                    continue;
                }
                $decision = $resumed?->decision($callId);
                if ($decision !== null && !$decision['approved']) {
                    $note = isset($decision['message']) ? ": {$decision['message']}" : '.';
                    $output = "The user rejected this call{$note} Don't retry it.";
                } elseif (($action['runs_on'] ?? null) === 'cencori') {
                    continue; // approved, and Cencori's to run: sending no result is the approval
                } elseif (!isset($tools[$name])) {
                    $output = "Error: there is no tool named {$name}.";
                } else {
                    $output = $tools[$name]->invoke($rc, $arguments);
                }
                $toolResults[] = ['action_id' => $callId, 'output' => $output];
                $finished = new ToolResult($callId, $name, $arguments, $output, $agent->name);
                $this->toolResults[] = $finished;
                if (isset($this->options['onToolEnd'])) {
                    ($this->options['onToolEnd'])($finished, $rc);
                }
                $this->items[] = ['type' => 'tool_output', 'agentName' => $agent->name, 'callId' => $callId, 'toolName' => $name, 'output' => $output];
                $this->emit(['type' => 'tool_output', 'callId' => $callId, 'toolName' => $name, 'output' => $output, 'agentName' => $agent->name]);
                if ($name === Human::HANDOFF_TOOL && !str_starts_with($output, 'Error')) {
                    $args = json_decode($arguments ?: '{}', true);
                    $this->emit(['type' => 'human_handoff', 'reason' => (string) ($args['reason'] ?? ''), 'agentName' => $agent->name]);
                }
            }

            $next = null;
            if ($handoffTo !== null) {
                $from = $agent->name;
                $agent = $handoffTo;
                $next = $this->nextFor($agent, $sessionId);
                $this->items[] = ['type' => 'handoff', 'from' => $from, 'to' => $agent->name];
                $this->emit(['type' => 'handoff', 'from' => $from, 'to' => $agent->name]);
                $this->emit(['type' => 'agent_updated', 'agent' => $agent]);
            }

            $turnsUsed++;
            $resumed = null;
            $response = $this->transport->resume($sessionId, $pending['actionId'], $toolResults, $next);
            $pending = null;
        }
    }
}

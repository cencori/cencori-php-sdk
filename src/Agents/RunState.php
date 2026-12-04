<?php

namespace Cencori\Agents;

/**
 * A paused run: tool calls waiting for a human. Approve or reject each, then pass the
 * state to Runner::run(). toJson() / fromJson() let the decision come later from another
 * process (Cencori keeps a paused session for 24 hours); the format is shared with the
 * TypeScript, Python and Go SDKs, so any of them can resume it.
 */
final class RunState implements \JsonSerializable
{
    /** @var array<string, array{approved: bool, message?: string}> */
    private array $decisions;

    /** @internal */
    public function __construct(
        public readonly string $sessionId,
        public readonly string $agentName,
        public readonly int $turnsUsed,
        public readonly array $usage,
        public readonly array $pending,
        array $decisions = [],
    ) {
        $this->decisions = $decisions;
    }

    public function approve(ToolApprovalItem|string $item): void
    {
        $this->decisions[is_string($item) ? $item : $item->callId] = ['approved' => true];
    }

    /** The model is told the call was rejected, with your message if given. */
    public function reject(ToolApprovalItem|string $item, ?string $message = null): void
    {
        $decision = ['approved' => false];
        if ($message !== null) {
            $decision['message'] = $message;
        }
        $this->decisions[is_string($item) ? $item : $item->callId] = $decision;
    }

    /** @internal */
    public function decision(string $callId): ?array
    {
        return $this->decisions[$callId] ?? null;
    }

    public function jsonSerialize(): array
    {
        return [
            'v' => 1,
            'sessionId' => $this->sessionId,
            'agentName' => $this->agentName,
            'turnsUsed' => $this->turnsUsed,
            'usage' => $this->usage,
            'pending' => $this->pending,
            'decisions' => $this->decisions ?: new \stdClass(),
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode($this);
    }

    public static function fromJson(string|array $json): self
    {
        $data = is_string($json) ? json_decode($json, true) : $json;
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || empty($data['sessionId']) || empty($data['pending'])) {
            throw new AgentsError('Not a Cencori agents run state.');
        }
        return new self($data['sessionId'], $data['agentName'] ?? '', (int) ($data['turnsUsed'] ?? 0),
            $data['usage'] ?? ['inputTokens' => 0, 'outputTokens' => 0, 'totalTokens' => 0], $data['pending'], $data['decisions'] ?? []);
    }
}

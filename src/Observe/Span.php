<?php

namespace Cencori\Observe;

/** A recorded step. End it with end(); Observe::trace() does that for you. */
final class Span
{
    /** @var array<string, string|int|float|bool|array> */
    public array $attributes = [];
    /** @var array[] */
    public array $events = [];
    public int $status = 0; // OTLP: 0 unset, 1 ok, 2 error
    public ?string $statusMessage = null;
    public ?int $endNano = null;

    public function __construct(
        public readonly string $name,
        public readonly string $traceId,
        public readonly string $spanId,
        public readonly ?string $parentSpanId,
        public readonly int $startNano,
        public readonly int $kind = 1, // OTLP INTERNAL; 3 is CLIENT
    ) {
    }

    public function setAttribute(string $key, string|int|float|bool|array $value): self
    {
        $this->attributes[$key] = $value;
        return $this;
    }

    public function recordError(\Throwable $error): self
    {
        $this->status = 2;
        $this->statusMessage = $error->getMessage();
        $this->events[] = ['name' => 'exception', 'time' => Observe::now(), 'attributes' => [
            'exception.type' => $error::class,
            'exception.message' => $error->getMessage(),
        ]];
        return $this;
    }

    /** Record the step's output (null for none) and end it. */
    public function end(mixed $output = null): void
    {
        if ($this->endNano !== null) {
            return;
        }
        if ($output !== null) {
            $this->attributes['output.value'] = Observe::text($output);
        }
        $this->endNano = Observe::now();
        Observe::finished($this);
    }
}

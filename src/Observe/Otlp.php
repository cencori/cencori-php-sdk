<?php

namespace Cencori\Observe;

/** @internal Spans as an OTLP/JSON ExportTraceServiceRequest. */
final class Otlp
{
    /** Attributes that carry what was said; dropped when content capture is off. */
    private const CONTENT_ATTRIBUTE = '/^(gen_ai\.(prompt|completion)\.\d+\.|gen_ai\.(input|output)\.messages$|gen_ai\.tool\.call\.(arguments|result)$|gen_ai\.system_instructions$|llm\.(input|output)_messages\.|llm\.prompts?\b|llm\.prompt_template\.|input\.value$|output\.value$|ai\.prompt|ai\.response\.(text|object|toolCalls|reasoning)|ai\.toolCall\.(args|input|result|output)$|traceloop\.entity\.(input|output)$)/';

    /** @param Span[] $spans */
    public static function export(array $spans, string $serviceName, bool $captureContent): array
    {
        $drop = !$captureContent;
        return ['resourceSpans' => [[
            'resource' => ['attributes' => self::keyValues(['service.name' => $serviceName, 'telemetry.sdk.name' => 'cencori-observe', 'telemetry.sdk.language' => 'php'], false)],
            'scopeSpans' => [[
                'scope' => ['name' => 'cencori'],
                'spans' => array_map(fn (Span $s) => array_filter([
                    'traceId' => $s->traceId,
                    'spanId' => $s->spanId,
                    'parentSpanId' => $s->parentSpanId,
                    'name' => $s->name,
                    'kind' => $s->kind,
                    'startTimeUnixNano' => (string) $s->startNano,
                    'endTimeUnixNano' => (string) ($s->endNano ?? $s->startNano),
                    'attributes' => self::keyValues($s->attributes, $drop),
                    'events' => array_map(fn ($e) => ['name' => $e['name'], 'timeUnixNano' => (string) $e['time'], 'attributes' => self::keyValues($e['attributes'], $drop)], $s->events),
                    'status' => array_filter(['code' => $s->status, 'message' => $s->statusMessage], fn ($v) => $v !== null),
                ], fn ($v) => $v !== null), $spans),
            ]],
        ]]];
    }

    private static function keyValues(array $attributes, bool $drop): array
    {
        $out = [];
        foreach ($attributes as $key => $value) {
            if ($drop && preg_match(self::CONTENT_ATTRIBUTE, (string) $key)) {
                continue;
            }
            $out[] = ['key' => (string) $key, 'value' => self::anyValue($value)];
        }
        return $out;
    }

    private static function anyValue(mixed $value): array
    {
        return match (true) {
            is_bool($value) => ['boolValue' => $value],
            is_int($value) => ['intValue' => (string) $value],
            is_float($value) => ['doubleValue' => $value],
            is_array($value) => ['arrayValue' => ['values' => array_map([self::class, 'anyValue'], array_values($value))]],
            default => ['stringValue' => (string) $value],
        };
    }
}

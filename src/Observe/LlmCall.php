<?php

namespace Cencori\Observe;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal One model call through the Guzzle middleware, recorded as an LLM span in OpenInference form. */
final class LlmCall
{
    private string $captured = '';
    private bool $stream = false;

    private function __construct(private Span $span, private string $shape)
    {
    }

    public static function shape(string $path): ?string
    {
        return match (true) {
            str_ends_with($path, '/chat/completions') => 'chat',
            str_ends_with($path, '/responses') => 'responses',
            str_ends_with($path, '/messages') => 'anthropic',
            str_ends_with($path, '/embeddings') => 'embeddings',
            str_ends_with($path, '/completions') => 'completions',
            default => null,
        };
    }

    private static function provider(string $host, string $shape): string
    {
        foreach (['openai.com' => 'openai', 'anthropic.com' => 'anthropic', 'cencori' => 'cencori', 'groq.com' => 'groq',
            'together' => 'together', 'mistral.ai' => 'mistral', 'deepseek' => 'deepseek', 'openrouter' => 'openrouter'] as $needle => $name) {
            if (str_contains($host, $needle)) {
                return $name;
            }
        }
        return $shape === 'anthropic' ? 'anthropic' : $host;
    }

    public static function start(RequestInterface $request, string $shape): self
    {
        $body = (string) $request->getBody();
        $request->getBody()->rewind();
        $parsed = json_decode($body, true);
        $parsed = is_array($parsed) ? $parsed : [];
        $provider = self::provider($request->getUri()->getHost(), $shape);
        $name = ['chat' => 'ChatCompletion', 'responses' => 'Response', 'anthropic' => 'Messages', 'embeddings' => 'Embeddings', 'completions' => 'Completion'][$shape];
        $span = Observe::startSpan($name, $shape === 'embeddings' ? 'EMBEDDING' : 'LLM', $body, 3);
        $span->setAttribute('input.mime_type', 'application/json')->setAttribute('llm.provider', $provider)->setAttribute('llm.system', $provider);
        if (is_string($parsed['model'] ?? null)) {
            $span->setAttribute('llm.model_name', $parsed['model']);
        }
        $i = 0;
        if (is_string($parsed['system'] ?? null) && $parsed['system'] !== '') { // Anthropic
            $span->setAttribute('llm.input_messages.0.message.role', 'system')->setAttribute('llm.input_messages.0.message.content', $parsed['system']);
            $i = 1;
        }
        foreach ((array) ($parsed['messages'] ?? []) as $message) {
            $span->setAttribute("llm.input_messages.{$i}.message.role", (string) ($message['role'] ?? ''));
            $span->setAttribute("llm.input_messages.{$i}.message.content", self::contentText($message['content'] ?? ''));
            $i++;
        }
        return new self($span, $shape);
    }

    public function response(ResponseInterface $response): ResponseInterface
    {
        if ($response->getStatusCode() >= 400) {
            $this->span->status = 2;
            $this->span->statusMessage = "HTTP {$response->getStatusCode()}";
        }
        $this->stream = str_contains($response->getHeaderLine('Content-Type'), 'event-stream');
        if (!$this->stream) {
            $this->captured = (string) $response->getBody();
            $this->finish();
            return $response->withBody(Utils::streamFor($this->captured));
        }
        // Streams are recorded as they are read; the span ends at the end of the stream.
        return $response->withBody(new RecordingStream($response->getBody(), function (string $all) {
            $this->captured = $all;
            $this->finish();
        }));
    }

    public function failed(mixed $reason): void
    {
        if ($reason instanceof \Throwable) {
            $this->span->recordError($reason);
        }
        $this->span->end();
    }

    private function finish(): void
    {
        [$model, $output, $in, $out] = $this->stream ? self::parseStream($this->captured) : self::parseBody($this->captured, $this->shape);
        if ($model !== null) {
            $this->span->setAttribute('llm.model_name', $model);
        }
        if ($output !== '') {
            $this->span->setAttribute('llm.output_messages.0.message.role', 'assistant')->setAttribute('llm.output_messages.0.message.content', $output);
        }
        if ($in > 0 || $out > 0) {
            $this->span->setAttribute('llm.token_count.prompt', $in)->setAttribute('llm.token_count.completion', $out)->setAttribute('llm.token_count.total', $in + $out);
        }
        $this->span->end($output !== '' ? $output : null);
    }

    private static function contentText(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (is_array($content)) {
            return implode("\n", array_filter(array_map(fn ($p) => is_array($p) && is_string($p['text'] ?? null) ? $p['text'] : null, $content)));
        }
        return '';
    }

    private static function tokens(array $usage, int &$in, int &$out): void
    {
        $in = max($in, (int) ($usage['prompt_tokens'] ?? 0) + (int) ($usage['input_tokens'] ?? 0));
        $out = max($out, (int) ($usage['completion_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0));
    }

    /** @return array{0: ?string, 1: string, 2: int, 3: int} model, output, input tokens, output tokens */
    private static function parseBody(string $raw, string $shape): array
    {
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return [null, '', 0, 0];
        }
        $in = $out = 0;
        self::tokens((array) ($body['usage'] ?? []), $in, $out);
        $output = match ($shape) {
            'chat', 'completions' => (string) (self::contentText($body['choices'][0]['message']['content'] ?? null) ?: ($body['choices'][0]['text'] ?? '')),
            'anthropic' => self::contentText($body['content'] ?? ''),
            'responses' => is_string($body['output_text'] ?? null) ? $body['output_text']
                : implode('', array_map(fn ($i) => self::contentText($i['content'] ?? ''), (array) ($body['output'] ?? []))),
            default => '',
        };
        return [is_string($body['model'] ?? null) ? $body['model'] : null, $output, $in, $out];
    }

    /** OpenAI-style and Anthropic-style server-sent events. */
    private static function parseStream(string $raw): array
    {
        $model = null;
        $text = '';
        $in = $out = 0;
        foreach (explode("\n", $raw) as $line) {
            if (!str_starts_with($line, 'data:')) {
                continue;
            }
            $e = json_decode(trim(substr($line, 5)), true);
            if (!is_array($e)) {
                continue;
            }
            $model = is_string($e['model'] ?? null) && $e['model'] !== '' ? $e['model'] : $model;
            if (is_array($e['usage'] ?? null)) {
                self::tokens($e['usage'], $in, $out);
            }
            switch ($e['type'] ?? null) {
                case 'message_start':
                    $model = $e['message']['model'] ?? $model;
                    self::tokens((array) ($e['message']['usage'] ?? []), $in, $out);
                    break;
                case 'content_block_delta':
                    $text .= (string) ($e['delta']['text'] ?? '');
                    break;
                case 'response.output_text.delta':
                    $text .= is_string($e['delta'] ?? null) ? $e['delta'] : '';
                    break;
                case 'response.completed':
                    $model = $e['response']['model'] ?? $model;
                    self::tokens((array) ($e['response']['usage'] ?? []), $in, $out);
                    break;
            }
            if (isset($e['choices'][0]['delta']['content']) && is_string($e['choices'][0]['delta']['content'])) {
                $text .= $e['choices'][0]['delta']['content'];
            }
        }
        return [$model, $text, $in, $out];
    }
}

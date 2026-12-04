<?php

namespace Cencori\Observe;

use GuzzleHttp\Client;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Cencori Observe: traces of your PHP AI app in Cencori → Observability.
 *
 *     Observe::start(); // first thing; reads CENCORI_API_KEY. Sent when the request ends.
 *
 *     // Model calls through Guzzle-based SDKs (openai-php/client, ...) with the middleware:
 *     $stack = \GuzzleHttp\HandlerStack::create();
 *     $stack->push(Observe::guzzleMiddleware());
 *     $openai = OpenAI::factory()->withApiKey($key)->withHttpClient(new \GuzzleHttp\Client(['handler' => $stack]))->make();
 *
 *     // Who a request is for, and steps of your own:
 *     Observe::setContext(userId: 'u_123', sessionId: 'chat_9');
 *     $answer = Observe::trace('answer-ticket', fn () => answerTicket($ticket), kind: 'AGENT', input: $ticket);
 *
 * Self-contained: spans go to Cencori's /v1/traces as OTLP/JSON with your Cencori key,
 * no OpenTelemetry install needed. The PHP counterpart of cencori/observe.
 */
final class Observe
{
    private const OFF = '/^(0|false|off)$/i';

    private static bool $started = false;
    private static array $options = [];
    /** @var Span[] finished, waiting to be sent */
    private static array $buffer = [];
    /** @var Span[] the steps currently open, innermost last */
    private static array $stack = [];
    private static array $context = [];
    private static ?string $traceId = null;

    /**
     * Start recording. Safe to call more than once: later calls change the options.
     *
     * @param array $options apiKey (default CENCORI_API_KEY), baseUrl (default CENCORI_BASE_URL, then
     *   https://cencori.com), serviceName (default CENCORI_SERVICE_NAME, OTEL_SERVICE_NAME, or the script's
     *   name), captureContent (default true; CENCORI_OBSERVE_CONTENT=false turns it off: Cencori still gets
     *   models, tokens, timing and errors), httpClient (a Guzzle client for sending), debug.
     * @return bool false when turned off (CENCORI_OBSERVE=false).
     */
    public static function start(array $options = []): bool
    {
        if (preg_match(self::OFF, (string) getenv('CENCORI_OBSERVE'))) {
            return false;
        }
        self::$options = $options + self::$options;
        if (!self::$started) {
            self::$started = true;
            register_shutdown_function([self::class, 'flush']);
        }
        return true;
    }

    /** Put a user, session, tags or metadata on every span from now on (one request: one context). */
    public static function setContext(?string $userId = null, ?string $sessionId = null, array $tags = [], array $metadata = []): void
    {
        self::$context = [
            'userId' => $userId ?? (self::$context['userId'] ?? null),
            'sessionId' => $sessionId ?? (self::$context['sessionId'] ?? null),
            'tags' => array_values(array_unique([...(self::$context['tags'] ?? []), ...$tags])),
            'metadata' => $metadata + (self::$context['metadata'] ?? []),
        ];
    }

    public static function clearContext(): void
    {
        self::$context = [];
    }

    /**
     * Record a step of your own (an agent run, a tool, a pipeline stage) around $fn; model calls
     * inside it become its children. Errors are recorded and re-thrown.
     *
     * @param string $kind AGENT, CHAIN, TOOL, RETRIEVER, LLM or EMBEDDING
     */
    public static function trace(string $name, callable $fn, string $kind = 'CHAIN', mixed $input = null): mixed
    {
        $span = self::startSpan($name, $kind, $input);
        try {
            $result = $fn($span);
            $span->end($result);
            return $result;
        } catch (\Throwable $error) {
            $span->recordError($error);
            $span->end();
            throw $error;
        }
    }

    /** Start a step to end yourself with $span->end($output). */
    public static function startSpan(string $name, string $kind = 'CHAIN', mixed $input = null, int $spanKind = 1): Span
    {
        $parent = end(self::$stack) ?: null;
        if ($parent === null) {
            self::$traceId = bin2hex(random_bytes(16));
        }
        $span = new Span($name, $parent?->traceId ?? self::$traceId, bin2hex(random_bytes(8)), $parent?->spanId, self::now(), $spanKind);
        $span->setAttribute('openinference.span.kind', strtoupper($kind));
        if ($input !== null) {
            $span->setAttribute('input.value', self::text($input));
        }
        $ctx = self::$context;
        if (!empty($ctx['userId'])) {
            $span->setAttribute('user.id', $ctx['userId']);
        }
        if (!empty($ctx['sessionId'])) {
            $span->setAttribute('session.id', $ctx['sessionId']);
        }
        if (!empty($ctx['tags'])) {
            $span->setAttribute('tag.tags', $ctx['tags']);
        }
        if (!empty($ctx['metadata'])) {
            $span->setAttribute('metadata', self::text($ctx['metadata']));
        }
        self::$stack[] = $span;
        return $span;
    }

    /** @internal */
    public static function finished(Span $span): void
    {
        self::$stack = array_values(array_filter(self::$stack, fn (Span $s) => $s !== $span));
        if (self::$started) {
            self::$buffer[] = $span;
        }
    }

    /**
     * A Guzzle middleware that records model calls (OpenAI and OpenAI-compatible chat,
     * completions, responses and embeddings; Anthropic messages), streams included.
     */
    public static function guzzleMiddleware(): callable
    {
        return static function (callable $handler): callable {
            return static function (RequestInterface $request, array $options) use ($handler) {
                $shape = LlmCall::shape($request->getUri()->getPath());
                if ($shape === null || $request->getMethod() !== 'POST') {
                    return $handler($request, $options);
                }
                $call = LlmCall::start($request, $shape);
                return $handler($request, $options)->then(
                    static function (ResponseInterface $response) use ($call) {
                        return $call->response($response);
                    },
                    static function ($reason) use ($call) {
                        $call->failed($reason);
                        return \GuzzleHttp\Promise\Create::rejectionFor($reason);
                    },
                );
            };
        };
    }

    /** Send every finished span. Runs on its own when the request ends; call it in long-running workers. */
    public static function flush(): bool
    {
        foreach (array_reverse(self::$stack) as $open) {
            $open->end();
        }
        if (!self::$buffer) {
            return true;
        }
        $spans = self::$buffer;
        self::$buffer = [];
        $key = self::$options['apiKey'] ?? (getenv('CENCORI_API_KEY') ?: null);
        if (!$key) {
            error_log('[cencori] observe: CENCORI_API_KEY is not set, so traces are not being sent to Cencori.');
            return false;
        }
        $base = rtrim(self::$options['baseUrl'] ?? (getenv('CENCORI_BASE_URL') ?: 'https://cencori.com'), '/');
        $payload = (string) json_encode(Otlp::export($spans, self::serviceName(), self::captureContent()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $headers = ['Authorization' => "Bearer {$key}", 'Content-Type' => 'application/json'];
        if (strlen($payload) > 1024 && function_exists('gzencode')) {
            $payload = (string) gzencode($payload);
            $headers['Content-Encoding'] = 'gzip';
        }
        $http = self::$options['httpClient'] ?? new Client(['timeout' => 10]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $response = $http->request('POST', $base . '/api/v1/traces', ['headers' => $headers, 'body' => $payload, 'http_errors' => false]);
                $status = $response->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    self::debug('sent ' . count($spans) . ' span(s)');
                    return true;
                }
                // Only a rate limit or Cencori's own failure is worth sending again.
                if ($status !== 429 && $status < 500) {
                    error_log("[cencori] observe: Cencori refused " . count($spans) . " span(s) ({$status}): " . substr((string) $response->getBody(), 0, 200));
                    return false;
                }
            } catch (\Throwable $e) {
                self::debug('sending failed: ' . $e->getMessage());
            }
            if ($attempt === 0) {
                usleep(500_000);
            }
        }
        return false;
    }

    private static function serviceName(): string
    {
        return self::$options['serviceName']
            ?? (getenv('CENCORI_SERVICE_NAME') ?: (getenv('OTEL_SERVICE_NAME') ?: (pathinfo($_SERVER['SCRIPT_NAME'] ?? 'app', PATHINFO_FILENAME) ?: 'app')));
    }

    private static function captureContent(): bool
    {
        return self::$options['captureContent'] ?? !preg_match(self::OFF, (string) getenv('CENCORI_OBSERVE_CONTENT'));
    }

    private static function debug(string $message): void
    {
        if (!empty(self::$options['debug']) || getenv('CENCORI_OBSERVE_DEBUG') === '1') {
            error_log("[cencori] observe: {$message}");
        }
    }

    /** @internal Nanoseconds since the epoch. */
    public static function now(): int
    {
        return (int) round(microtime(true) * 1e9);
    }

    /** @internal */
    public static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? '' : $json;
    }

    /** @internal For tests: forget everything recorded and the options. */
    public static function reset(): void
    {
        self::$buffer = [];
        self::$stack = [];
        self::$context = [];
        self::$options = [];
    }
}

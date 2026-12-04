<?php

namespace Cencori\Tests;

use Cencori\Observe\Observe;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class ObserveTest extends TestCase
{
    private FakeCencori $cencori;

    protected function setUp(): void
    {
        Observe::reset();
        $this->cencori = new FakeCencori(array_fill(0, 5, new Response(200, [], '{}')));
        Observe::start(['apiKey' => 'csk_test', 'baseUrl' => 'https://cencori.test', 'serviceName' => 'tests', 'httpClient' => $this->cencori->client]);
    }

    protected function tearDown(): void
    {
        Observe::reset();
    }

    /** @return array<string, array> spans by name from what Cencori received */
    private function sent(): array
    {
        $spans = [];
        foreach ($this->cencori->history as $entry) {
            $raw = (string) $entry['request']->getBody();
            if ($entry['request']->getHeaderLine('Content-Encoding') === 'gzip') {
                $raw = gzdecode($raw);
            }
            foreach (json_decode($raw, true)['resourceSpans'][0]['scopeSpans'][0]['spans'] as $span) {
                $spans[$span['name']] = $span;
            }
        }
        return $spans;
    }

    private static function attrs(array $span): array
    {
        $out = [];
        foreach ($span['attributes'] as $kv) {
            $out[$kv['key']] = array_values($kv['value'])[0];
        }
        return $out;
    }

    private static function llmClient(Response ...$responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Observe::guzzleMiddleware());
        return new Client(['handler' => $stack]);
    }

    public function test_steps_and_context_reach_cencori(): void
    {
        Observe::setContext(userId: 'u_1', sessionId: 's_1', tags: ['beta'], metadata: ['plan' => 'pro']);
        $answer = Observe::trace('answer', fn () => Observe::trace('lookup', fn () => '42', 'TOOL', 'meaning?'), 'AGENT', 'meaning of life?');
        $this->assertSame('42', $answer);
        $this->assertTrue(Observe::flush());

        $request = $this->cencori->request(0);
        $this->assertSame(['/api/v1/traces', ['Bearer csk_test']], [$request['path'], $request['headers']['Authorization']]);
        $spans = $this->sent();
        $outer = $spans['answer'];
        $inner = $spans['lookup'];
        $this->assertSame($outer['spanId'], $inner['parentSpanId']);
        $this->assertSame($outer['traceId'], $inner['traceId']);
        $this->assertSame(32, strlen($outer['traceId']));
        $a = self::attrs($outer);
        $this->assertSame(['AGENT', 'meaning of life?', '42', 'u_1', 's_1'], [$a['openinference.span.kind'], $a['input.value'], $a['output.value'], $a['user.id'], $a['session.id']]);
        $this->assertSame('TOOL', self::attrs($inner)['openinference.span.kind']);
    }

    public function test_errors_are_recorded(): void
    {
        try {
            Observe::trace('fails', fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }
        Observe::flush();
        $span = $this->sent()['fails'];
        $this->assertSame(2, $span['status']['code']);
        $this->assertSame('exception', $span['events'][0]['name']);
    }

    public function test_openai_call_is_recorded(): void
    {
        Observe::setContext(userId: 'u_9');
        $client = self::llmClient(new Response(200, ['Content-Type' => 'application/json'],
            '{"model":"gpt-4o-mini","choices":[{"message":{"role":"assistant","content":"hi there"}}],"usage":{"prompt_tokens":3,"completion_tokens":2}}'));
        $response = $client->post('https://api.openai.com/v1/chat/completions', ['json' => ['model' => 'gpt-4o-mini', 'messages' => [['role' => 'user', 'content' => 'hello']]]]);
        $this->assertStringContainsString('hi there', (string) $response->getBody(), 'the app still reads the body');
        Observe::flush();
        $a = self::attrs($this->sent()['ChatCompletion']);
        $this->assertSame(['LLM', 'gpt-4o-mini', '3', '2', 'hi there', 'u_9', 'hello', 'openai'], [
            $a['openinference.span.kind'], $a['llm.model_name'], $a['llm.token_count.prompt'], $a['llm.token_count.completion'],
            $a['output.value'], $a['user.id'], $a['llm.input_messages.0.message.content'], $a['llm.provider'],
        ]);
    }

    public function test_anthropic_stream_is_recorded(): void
    {
        $sse = '';
        foreach ([
            ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 12]]],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'Hel']],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'lo']],
            ['type' => 'message_delta', 'usage' => ['output_tokens' => 4]],
        ] as $event) {
            $sse .= "event: x\ndata: " . json_encode($event) . "\n\n";
        }
        $client = self::llmClient(new Response(200, ['Content-Type' => 'text/event-stream'], $sse));
        $response = $client->post('https://api.anthropic.com/v1/messages', ['json' => [
            'model' => 'claude-sonnet-5-5', 'system' => 'Be brief.', 'stream' => true,
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'hi']]]],
        ], 'stream' => true]);
        $body = $response->getBody();
        while (!$body->eof()) {
            $body->read(16);
        }
        Observe::flush();
        $a = self::attrs($this->sent()['Messages']);
        $this->assertSame(['claude-sonnet-5-5', 'Hello', '12', '4', 'Be brief.', 'hi'], [
            $a['llm.model_name'], $a['output.value'], $a['llm.token_count.prompt'], $a['llm.token_count.completion'],
            $a['llm.input_messages.0.message.content'], $a['llm.input_messages.1.message.content'],
        ]);
    }

    public function test_other_requests_pass_through_and_content_off(): void
    {
        $client = self::llmClient(new Response(200, [], 'ok'));
        $this->assertSame('ok', (string) $client->get('https://example.com/health')->getBody());

        Observe::start(['captureContent' => false]);
        Observe::trace('secret-step', fn () => null, input: 'my password is hunter2');
        Observe::flush();
        $spans = $this->sent();
        $this->assertArrayNotHasKey('example.com', $spans);
        $a = self::attrs($spans['secret-step']);
        $this->assertArrayNotHasKey('input.value', $a);
        $this->assertSame('CHAIN', $a['openinference.span.kind']);
    }
}

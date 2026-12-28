<?php

namespace Cencori\Tests;

use Cencori\Cencori;
use Cencori\Errors\{
    AuthenticationError,
    CencoriError,
    InsufficientCreditsError,
    RateLimitError,
    SafetyError,
};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StreamErrorsTest extends TestCase
{
    private const MESSAGES = [['role' => 'user', 'content' => 'Hi']];

    private static function stream(string $method, FakeCencori $fake): \Generator
    {
        $ai = (new Cencori(['apiKey' => 'csk_test', 'httpClient' => $fake->client]))->ai;

        return match ($method) {
            'chatStream' => $ai->chatStream(self::MESSAGES),
            'ragStream' => $ai->ragStream('gpt-4o', self::MESSAGES, 'docs'),
            'responsesStream' => $ai->responsesStream('gpt-4o', 'Hi'),
        };
    }

    public static function errors(): iterable
    {
        foreach (['chatStream', 'ragStream', 'responsesStream'] as $method) {
            yield "$method 401" => [$method, 401, ['error' => 'Bad key'], AuthenticationError::class];
            yield "$method 429" => [$method, 429, ['error' => 'Slow down'], RateLimitError::class];
            yield "$method 402" => [$method, 402, ['error' => 'Top up'], InsufficientCreditsError::class];
            yield "$method 400 safety" => [$method, 400, ['error' => 'Blocked', 'reasons' => ['pii']], SafetyError::class];
            yield "$method 500" => [$method, 500, ['error' => 'Broken'], CencoriError::class];
        }
    }

    #[DataProvider('errors')]
    public function test_stream_throws_sdk_errors(string $method, int $status, array $body, string $expected): void
    {
        $fake = new FakeCencori([FakeCencori::json($status, $body)]);

        try {
            iterator_to_array(self::stream($method, $fake), false);
            $this->fail('Expected an error');
        } catch (CencoriError $e) {
            $this->assertSame($expected, $e::class);
            $this->assertSame($status, $e->getStatusCode());
        }
        $this->assertCount(1, $fake->history);
    }

    public function test_stream_error_keeps_the_server_message(): void
    {
        $fake = new FakeCencori([FakeCencori::json(404, ['error' => 'Unknown model', 'code' => 'MODEL_NOT_FOUND'])]);

        try {
            iterator_to_array(self::stream('chatStream', $fake), false);
            $this->fail('Expected an error');
        } catch (CencoriError $e) {
            $this->assertSame('Unknown model', $e->getMessage());
            $this->assertSame('MODEL_NOT_FOUND', $e->getErrorCode());
        }
    }

    public function test_successful_streams_still_yield_chunks(): void
    {
        $fake = new FakeCencori([
            FakeCencori::sse([['message', ['delta' => 'Hel']], ['message', ['delta' => 'lo']]]),
            FakeCencori::sse([['message', ['type' => 'content', 'delta' => 'Hi']]]),
            FakeCencori::sse([['response.output_text.delta', ['delta' => 'Hey']]]),
        ]);

        $chat = iterator_to_array(self::stream('chatStream', $fake), false);
        $this->assertSame(['Hel', 'lo'], array_map(fn ($c) => $c->delta, $chat));
        $this->assertSame([['type' => 'content', 'delta' => 'Hi']], iterator_to_array(self::stream('ragStream', $fake), false));
        $this->assertSame(
            [['type' => 'response.output_text.delta', 'data' => ['delta' => 'Hey']]],
            iterator_to_array(self::stream('responsesStream', $fake), false),
        );
        $this->assertSame(['/api/ai/chat', '/api/ai/rag', '/v1/responses'], $fake->paths());
    }
}

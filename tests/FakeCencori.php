<?php

namespace Cencori\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** A scripted Cencori: answers requests in order and records them. */
final class FakeCencori
{
    public array $history = [];
    public Client $client;
    private MockHandler $mock;

    public function __construct(array $responses = [])
    {
        $this->mock = new MockHandler($responses);
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->client = new Client(['handler' => $stack]);
    }

    public static function json(int $status, array $body, array $headers = []): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'] + $headers, json_encode($body));
    }

    public static function sse(array $events, array $headers = []): Response
    {
        $text = '';
        foreach ($events as [$name, $data]) {
            $text .= "event: {$name}\ndata: " . json_encode($data) . "\n\n";
        }
        return new Response(200, ['Content-Type' => 'text/event-stream'] + $headers, $text);
    }

    /** @return array{method: string, path: string, query: string, body: ?array, headers: array} */
    public function request(int $i): array
    {
        $r = $this->history[$i]['request'];
        return [
            'method' => $r->getMethod(),
            'path' => $r->getUri()->getPath(),
            'query' => $r->getUri()->getQuery(),
            'body' => json_decode((string) $r->getBody(), true),
            'headers' => $r->getHeaders(),
        ];
    }

    public function paths(): array
    {
        return array_map(fn ($h) => $h['request']->getUri()->getPath(), $this->history);
    }
}

<?php

namespace Cencori\Agents;

use Cencori\Cencori;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal HTTP to Cencori: sessions, turns, approvals, Web and human handoff. */
final class Transport
{
    private string $apiKey;
    private string $baseUrl;
    private ClientInterface $http;

    public function __construct(array $options = [])
    {
        $key = $options['apiKey'] ?? (getenv('CENCORI_API_KEY') ?: null);
        if (!$key) {
            throw new CencoriRunError('No Cencori API key. Pass apiKey or set CENCORI_API_KEY (a secret project key, csk_...).', errorCode: 'missing_api_key');
        }
        $this->apiKey = $key;
        $this->baseUrl = rtrim($options['baseUrl'] ?? (getenv('CENCORI_BASE_URL') ?: 'https://cencori.com'), '/');
        // No overall timeout: a turn streams for as long as the model writes.
        $this->http = $options['httpClient'] ?? new Client(['connect_timeout' => 15]);
    }

    private function send(string $method, string $path, ?array $body, string $sessionId = '', bool $stream = true): ResponseInterface
    {
        $options = [
            'headers' => [
                'Cencori-Api-Key' => $this->apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'text/event-stream, application/json',
            ],
            'http_errors' => false,
            'stream' => $stream,
        ];
        if ($body !== null) {
            $options['body'] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        try {
            $response = $this->http->request($method, $this->baseUrl . $path, $options);
        } catch (\Throwable $e) {
            throw new CencoriRunError($e->getMessage(), errorCode: 'network', sessionId: $sessionId ?: null);
        }
        $status = $response->getStatusCode();
        if ($status < 200 || $status > 299) {
            $data = json_decode((string) $response->getBody(), true);
            [$message, $code] = is_array($data) ? Cencori::errorMessage($data) : [null, null];
            throw new CencoriRunError($message ?? "Cencori returned {$status}", $status, $code,
                $sessionId ?: ($response->getHeaderLine('X-Cencori-Session-Id') ?: null));
        }
        return $response;
    }

    private static function sessionPath(string $id, string $rest = ''): string
    {
        return '/v1/sessions/' . rawurlencode($id) . $rest;
    }

    private static function streaming(array $body): array
    {
        return $body + ['stream' => true, 'pause_on_tool_calls' => true];
    }

    /**
     * Create a session and run its first turn in one request. Servers that predate this
     * answer with the plain session JSON; the turn then goes in a second request.
     *
     * @return array{0: string, 1: ResponseInterface}
     */
    public function createSessionWithTurn(array $metadata, array $turn, ?string $agentId): array
    {
        $body = ['metadata' => $metadata, 'turn' => self::streaming($turn)];
        if ($agentId !== null) {
            $body['agent_id'] = $agentId;
        }
        $response = $this->send('POST', '/v1/sessions', $body);
        $id = $response->getHeaderLine('X-Cencori-Session-Id');
        if ($id !== '') {
            return [$id, $response];
        }
        $created = json_decode((string) $response->getBody(), true);
        if (!is_array($created) || empty($created['id'])) {
            throw new CencoriRunError('Cencori did not return a session id.');
        }
        return [$created['id'], $this->turn($created['id'], $turn)];
    }

    public function turn(string $sessionId, array $body): ResponseInterface
    {
        return $this->send('POST', self::sessionPath($sessionId, '/turns'), self::streaming($body), $sessionId);
    }

    public function resume(string $sessionId, string $actionId, array $results, ?array $next): ResponseInterface
    {
        $body = ['action_id' => $actionId, 'tool_results' => $results];
        if ($next !== null) {
            $body['next'] = $next;
        }
        return $this->send('POST', self::sessionPath($sessionId, '/approve'), $body, $sessionId);
    }

    public function json(string $method, string $path, ?array $body = null, string $sessionId = ''): array
    {
        $data = json_decode((string) $this->send($method, $path, $body, $sessionId, false)->getBody(), true);
        return is_array($data) ? $data : [];
    }

    public function web(string $endpoint, array $body): array
    {
        return $this->json('POST', "/api/v1/web/{$endpoint}", $body);
    }

    public function human(string $sessionId, array $body): array
    {
        return $this->json('POST', self::sessionPath($sessionId, '/human'), $body, $sessionId);
    }

    public function humanStatus(string $sessionId, ?string $after = null): array
    {
        $query = $after !== null ? '?after=' . rawurlencode($after) : '';
        return $this->json('GET', self::sessionPath($sessionId, '/human') . $query, null, $sessionId);
    }

    /**
     * A turn's server-sent events as [name, data] pairs.
     *
     * @return \Generator<int, array{0: string, 1: array}>
     */
    public static function events(ResponseInterface $response): \Generator
    {
        $body = $response->getBody();
        $buffer = '';
        $name = 'message';
        $data = [];
        $flush = function () use (&$name, &$data): ?array {
            if (!$data) {
                $name = 'message';
                return null;
            }
            $raw = implode("\n", $data);
            $event = [$name, json_decode($raw, true) ?? ['raw' => $raw]];
            $name = 'message';
            $data = [];
            return $event;
        };
        while (!$body->eof()) {
            $buffer .= $body->read(8192);
            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $newline), "\r");
                $buffer = substr($buffer, $newline + 1);
                if ($line === '') {
                    if ($event = $flush()) {
                        yield $event;
                    }
                } elseif (str_starts_with($line, 'event:')) {
                    $name = trim(substr($line, 6));
                } elseif (str_starts_with($line, 'data:')) {
                    $value = substr($line, 5);
                    $data[] = str_starts_with($value, ' ') ? substr($value, 1) : $value;
                }
            }
        }
        foreach (explode("\n", $buffer) as $line) {
            if (str_starts_with($line, 'event:')) {
                $name = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $data[] = ltrim(substr($line, 5), ' ');
            }
        }
        if ($event = $flush()) {
            yield $event;
        }
        $body->close();
    }
}

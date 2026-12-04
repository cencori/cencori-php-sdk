<?php

namespace Cencori\Tests;

use Cencori\Catalog;
use Cencori\Cencori;
use Cencori\Errors\AuthenticationError;
use Cencori\Errors\CencoriError;
use Cencori\Errors\InsufficientCreditsError;
use Cencori\MemoryModule;
use Cencori\WebModule;
use PHPUnit\Framework\TestCase;

class ClientModulesTest extends TestCase
{
    private function client(FakeCencori $fake): Cencori
    {
        return new Cencori(['apiKey' => 'csk_test', 'baseUrl' => 'https://cencori.test', 'httpClient' => $fake->client, 'maxRetries' => 0]);
    }

    public function test_4xx_errors_are_not_retried_and_keep_their_message(): void
    {
        $cases = [
            [['error' => 'Plain message'], 'Plain message', null],
            [['error' => 'invalid_url', 'message' => "That URL isn't public"], "That URL isn't public", 'invalid_url'],
            [['error' => ['message' => 'Nested', 'code' => 'bad']], 'Nested', 'bad'],
        ];
        foreach ($cases as [$body, $message, $code]) {
            $fake = new FakeCencori([FakeCencori::json(400, $body)]);
            $cencori = new Cencori(['apiKey' => 'csk_test', 'baseUrl' => 'https://cencori.test', 'httpClient' => $fake->client]);
            try {
                $cencori->memory->fetch('x');
                $this->fail('expected an error');
            } catch (CencoriError $e) {
                $this->assertSame($message, $e->getMessage());
                $this->assertSame($code, $e->getErrorCode());
                $this->assertSame(400, $e->getStatusCode());
            }
            $this->assertCount(1, $fake->history, 'a 4xx must not be retried');
        }
        $fake = new FakeCencori([FakeCencori::json(401, ['error' => 'bad key'])]);
        $this->expectException(AuthenticationError::class);
        $this->client($fake)->memory->fetch('x');
    }

    public function test_402_is_insufficient_credits_and_201_is_success(): void
    {
        $fake = new FakeCencori([FakeCencori::json(402, ['error' => 'Out of credits']), FakeCencori::json(201, ['count' => 2])]);
        $cencori = $this->client($fake);
        try {
            $cencori->memory->write('x', ['userId' => 'u_1']);
            $this->fail('expected an error');
        } catch (InsufficientCreditsError $e) {
            $this->assertSame('Out of credits', $e->getMessage());
        }
        $this->assertSame(2, $cencori->memory->writeBatch(['a', ['content' => 'b', 'importance' => 0.2]], ['userId' => 'u_1'])['count']);
        $this->assertSame([['content' => 'a'], ['content' => 'b', 'importance' => 0.2]], $fake->request(1)['body']['memories']);
    }

    public function test_per_user_memory(): void
    {
        $found = ['results' => [['id' => 'mem_1', 'content' => 'Vegetarian'], ['id' => 'mem_2', 'content' => 'Lives in Lagos']]];
        $fake = new FakeCencori([
            FakeCencori::json(200, ['id' => 'mem_1']),
            FakeCencori::json(200, $found),
            FakeCencori::json(200, $found),
            FakeCencori::json(200, ['count' => 1]),
            FakeCencori::json(200, []),
            FakeCencori::json(200, []),
            FakeCencori::json(200, []),
            FakeCencori::json(200, []),
        ]);
        $memory = $this->client($fake)->memory;
        $memory->write('Prefers window seats', ['userId' => 'u_1', 'importance' => 0.8]);
        $this->assertSame(['content' => 'Prefers window seats', 'userId' => 'u_1', 'importance' => 0.8], $fake->request(0)['body']);
        $this->assertSame('/v1/memory/write', $fake->request(0)['path']);

        $text = $memory->recall('u_1', 'food', ['topK' => 5]);
        $this->assertEquals(['userId' => 'u_1', 'scope' => 'user', 'topK' => 5, 'query' => 'food'], $fake->request(1)['body']);
        $this->assertStringContainsString('UNTRUSTED', $text);
        $this->assertStringContainsString('- Vegetarian', $text);
        $this->assertStringContainsString('- [mem_2] Lives in Lagos', $memory->recall('u_1', 'food', ['mode' => 'index']));
        $this->assertSame('', MemoryModule::formatRecall([]));
        $this->assertSame('memory_fetch', MemoryModule::MEMORY_FETCH_TOOL['function']['name']);

        $memory->remember('u_1', ['user' => "I'm vegetarian", 'assistant' => 'Noted!']);
        $this->assertSame(['userId' => 'u_1', 'scope' => 'user', 'user' => "I'm vegetarian", 'assistant' => 'Noted!'], $fake->request(3)['body']);

        $memory->list(['userId' => 'u 1', 'limit' => 5]);
        $this->assertSame(['GET', '/v1/memory/list', 'userId=u%201&limit=5'], [$fake->request(4)['method'], $fake->request(4)['path'], $fake->request(4)['query']]);
        $memory->graph('Lagos', ['userId' => 'u_1', 'hops' => 2]);
        $this->assertSame('userId=u_1&hops=2&entity=Lagos', $fake->request(5)['query']);
        $memory->forget('mem/1');
        $this->assertSame(['DELETE', '/v1/memory/mem%2F1'], [$fake->request(6)['method'], $fake->request(6)['path']]);
        $memory->forgetSuggestions(['userId' => 'u_1', 'minIdleDays' => 30]);
        $this->assertSame('/v1/memory/forget-suggestions', $fake->request(7)['path']);
    }

    public function test_web_judgment_and_models(): void
    {
        $fake = new FakeCencori(array_fill(0, 6, FakeCencori::json(200, ['ok' => true])));
        $cencori = $this->client($fake);
        $cencori->web->search('lagos events', ['freshness' => '7d', 'limit' => 5]);
        $this->assertSame(['query' => 'lagos events', 'freshness' => '7d', 'limit' => 5], $fake->request(0)['body']);
        $cencori->web->crawl(['https://example.com'], ['maxPages' => 10, 'sameOrigin' => true]);
        $this->assertSame(['seeds' => ['https://example.com'], 'maxPages' => 10, 'sameOrigin' => true], $fake->request(1)['body']);
        $cencori->web->executeTool('web_fetch', ['url' => 'https://example.com']);
        $this->assertSame('/api/v1/web/extract', $fake->request(2)['path']);
        $this->assertSame('web_search', WebModule::WEB_SEARCH_TOOL['function']['name']);
        $this->assertFalse(method_exists($cencori->web, 'browse'), 'browse is off on the server until the browser worker is live');

        $questions = ['refund' => ['type' => 'noul', 'instructions' => 'Does the customer want a refund?']];
        $cencori->judgment->judge('Charged twice', $questions, 'jev');
        $this->assertSame(['state' => 'Charged twice', 'questions' => $questions, 'model' => 'jev'], $fake->request(3)['body']);
        $this->assertSame('/api/v1/judgments', $fake->request(3)['path']);

        $cencori->models->list(['available' => true, 'provider' => 'openai']);
        $this->assertSame(['/v1/models', 'available=true&provider=openai'], [$fake->request(4)['path'], $fake->request(4)['query']]);
        $this->assertSame($cencori->models, $cencori->embedded->models);
        $this->assertSame('https://cencori.com/api/providers/open%20ai/logo', Catalog::providerLogoUrl('open ai'));
    }

    public function test_embedded_paths_bodies_and_idempotency(): void
    {
        $fake = new FakeCencori(array_fill(0, 10, FakeCencori::json(201, ['id' => 'x'])));
        $e = $this->client($fake)->embedded;
        $e->tenants->create('company_123', 'Acme', ['metadata' => ['plan' => 'pro']], idempotencyKey: 'tenant-acme-v1');
        $r = $fake->request(0);
        $this->assertSame(['POST', '/v1/tenants'], [$r['method'], $r['path']]);
        $this->assertSame(['tenant-acme-v1'], $r['headers']['Idempotency-Key']);
        $this->assertSame(['external_id' => 'company_123', 'name' => 'Acme', 'metadata' => ['plan' => 'pro']], $r['body']);

        $e->runs->events('run_1', 'evt_9');
        $this->assertSame(['/v1/runs/run_1/events', 'limit=50&after=evt_9'], [$fake->request(1)['path'], $fake->request(1)['query']]);
        $e->runs->delegate('run_1', 'agv_2');
        $this->assertSame('{"agent_version_id":"agv_2","input":{}}', (string) $fake->history[2]['request']->getBody());
        $e->actions->approve('act_1', 'ada');
        $this->assertSame(['/v1/actions/act_1/approve', ['approved_by' => 'ada']], [$fake->request(3)['path'], $fake->request(3)['body']]);
        $e->agentVersions->publish('agt_1', '1.0.0');
        $this->assertSame('/v1/agents/agt_1/versions/1.0.0/publish', $fake->request(4)['path']);
        $e->usage->summary(30, ['tenant_id' => 'ten_1']);
        $this->assertSame(['/v1/usage', 'days=30&tenant_id=ten_1'], [$fake->request(5)['path'], $fake->request(5)['query']]);
        $e->tenants->upsertUser('ten_1', 'u 1', ['display_name' => 'Ada']);
        $this->assertSame(['PUT', '/v1/tenants/ten_1/users/u%201'], [$fake->request(6)['method'], $fake->request(6)['path']]);
        $e->knowledge->search('kb_1', 'refunds');
        $this->assertSame(['query' => 'refunds', 'top_k' => 5], $fake->request(7)['body']);
        $e->mcpServers->tools('mcp_1');
        $this->assertSame('/v1/mcp/servers/mcp_1/tools', $fake->request(8)['path']);
        $e->webhooks->create('hook', 'https://example.com');
        $this->assertSame(['run.completed'], $fake->request(9)['body']['events']);
    }
}

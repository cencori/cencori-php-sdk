<?php

namespace Cencori\Tests;

use Cencori\Agents\Agent;
use Cencori\Agents\CencoriRunError;
use Cencori\Agents\Guardrail;
use Cencori\Agents\GuardrailResult;
use Cencori\Agents\GuardrailTripwireTriggered;
use Cencori\Agents\MaxTurnsExceededError;
use Cencori\Agents\RunContext;
use Cencori\Agents\Runner;
use Cencori\Agents\RunState;
use Cencori\Agents\Tool;
use PHPUnit\Framework\TestCase;

class AgentsTest extends TestCase
{
    private static function completed(string $text): array
    {
        return [
            ['turn.started', ['turn_number' => 1]],
            ['output_text.delta', ['delta' => $text]],
            ['turn.completed', [
                'output' => ['output' => []],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'total_tokens' => 15],
                'trace' => ['model' => 'gpt-5.6-luna', 'provider' => 'openai', 'cost_usd' => 0, 'provider_cost_usd' => 0.002],
            ]],
        ];
    }

    private static function paused(array ...$actions): array
    {
        $list = array_map(fn ($a) => [
            'action_id' => $a['id'],
            'tool' => $a['tool'],
            'arguments' => json_encode($a['args'] ?? new \stdClass()),
            'needs_approval' => $a['approval'] ?? false,
        ] + (isset($a['runsOn']) ? ['runs_on' => $a['runsOn']] : []), $actions);
        return [['turn.paused', [
            'action_id' => $actions[0]['id'],
            'tool' => $actions[0]['tool'],
            'actions' => $list,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'total_tokens' => 120],
        ]]];
    }

    /** The first answer creates a session (its id in a header); later ones are plain turns. */
    private static function fake(array ...$turns): FakeCencori
    {
        $responses = [];
        foreach ($turns as $i => $events) {
            $responses[] = FakeCencori::sse($events, $i === 0 ? ['X-Cencori-Session-Id' => 'ses_1'] : []);
        }
        return new FakeCencori($responses);
    }

    private static function options(FakeCencori $fake, array $extra = []): array
    {
        return $extra + ['apiKey' => 'csk_test', 'baseUrl' => 'https://cencori.test', 'httpClient' => $fake->client];
    }

    private static function getOrder(): Tool
    {
        return Tool::fromCallable(
            /**
             * Look up an order.
             *
             * @param string $orderId The order number.
             */
            fn (string $orderId) => ['id' => $orderId, 'status' => 'shipped'],
            name: 'get_order',
        );
    }

    public function test_answers_in_one_turn(): void
    {
        $fake = self::fake(self::completed('Hello!'));
        $agent = new Agent(name: 'Greeter', instructions: 'Be kind.', model: 'gpt-4o');
        $result = Runner::run($agent, 'Hi', self::options($fake));

        $this->assertSame('Hello!', $result->finalOutput);
        $this->assertSame('ses_1', $result->sessionId);
        $this->assertSame($agent, $result->lastAgent);
        $this->assertSame(15, $result->usage['totalTokens']);
        $this->assertSame('gpt-5.6-luna', $result->steps[0]['model']);
        $body = $fake->request(0)['body'];
        $this->assertSame('/v1/sessions', $fake->request(0)['path']);
        $this->assertSame('Be kind.', $body['turn']['instructions']);
        $this->assertTrue($body['turn']['pause_on_tool_calls']);
        $this->assertSame(['sdk' => 'cencori/agents', 'sdk_language' => 'php', 'agent' => 'Greeter'], $body['metadata']);
    }

    public function test_legacy_server(): void
    {
        $fake = new FakeCencori([FakeCencori::json(201, ['id' => 'ses_1']), FakeCencori::sse(self::completed('Hi'))]);
        $result = Runner::run(new Agent(name: 'A'), 'Hi', self::options($fake));
        $this->assertSame('Hi', $result->finalOutput);
        $this->assertSame(['/v1/sessions', '/v1/sessions/ses_1/turns'], $fake->paths());
    }

    public function test_runs_tools_locally(): void
    {
        $fake = self::fake(self::paused(['id' => 'a1', 'tool' => 'get_order', 'args' => ['orderId' => '1042']]), self::completed('It shipped.'));
        $seen = [];
        $agent = new Agent(name: 'Support', tools: [self::getOrder()]);
        $result = Runner::run($agent, 'Where is 1042?', self::options($fake, ['onToolEnd' => function ($r) use (&$seen) {
            $seen[] = $r->output;
        }]));

        $this->assertSame('It shipped.', $result->finalOutput);
        $this->assertSame(['/v1/sessions', '/v1/sessions/ses_1/approve'], $fake->paths());
        $approve = $fake->request(1)['body'];
        $this->assertSame('a1', $approve['action_id']);
        $this->assertSame(['id' => '1042', 'status' => 'shipped'], json_decode($approve['tool_results'][0]['output'], true));
        $this->assertCount(1, $seen);
        $this->assertSame(['tool_call', 'tool_output', 'message'], array_column($result->newItems, 'type'));
        $this->assertSame(135, $result->usage['totalTokens']);
        $wired = $fake->request(0)['body']['turn']['tools'][0]['function'];
        $this->assertSame('get_order', $wired['name']);
        $this->assertSame('Look up an order.', $wired['description']);
        $this->assertSame(['orderId'], $wired['parameters']['required']);
        $this->assertSame('The order number.', $wired['parameters']['properties']['orderId']['description']);
    }

    public function test_run_context_and_bad_arguments(): void
    {
        $who = Tool::fromCallable(fn (RunContext $rc, bool $loud = false) => $loud ? strtoupper($rc->context['user']) : $rc->context['user'], name: 'whoami', description: 'Who is asking.');
        $fake = self::fake(self::paused(['id' => 'a1', 'tool' => 'whoami', 'args' => ['loud' => true]]), self::completed('Ada'));
        Runner::run(new Agent(name: 'A', tools: [$who]), '?', self::options($fake, ['context' => ['user' => 'ada']]));
        $this->assertSame('ADA', $fake->request(1)['body']['tool_results'][0]['output']);
        $this->assertArrayNotHasKey('rc', $fake->request(0)['body']['turn']['tools'][0]['function']['parameters']['properties']);

        $fake = self::fake(self::paused(['id' => 'a1', 'tool' => 'get_order', 'args' => ['wrong' => 1]]), self::completed('Sorry'));
        Runner::run(new Agent(name: 'A', tools: [self::getOrder()]), '?', self::options($fake));
        $this->assertStringStartsWith('Error running get_order', $fake->request(1)['body']['tool_results'][0]['output']);
    }

    public function test_approval_through_json(): void
    {
        $refund = Tool::fromCallable(fn (string $orderId) => "refunded {$orderId}", name: 'refund', description: 'Refund an order.', needsApproval: true);
        $fake = self::fake(self::paused(['id' => 'a1', 'tool' => 'refund', 'args' => ['orderId' => '7'], 'approval' => true]), self::completed('Done.'));
        $agent = new Agent(name: 'Support', tools: [$refund]);
        $first = Runner::run($agent, 'Refund 7', self::options($fake));
        $this->assertNull($first->finalOutput);
        $this->assertSame('refund', $first->interruptions[0]->toolName);
        $this->assertTrue($fake->request(0)['body']['turn']['tools'][0]['needsApproval']);

        $json = $first->state->toJson();
        $this->assertStringContainsString('"v":1', $json);
        $state = RunState::fromJson($json);
        $state->approve($first->interruptions[0]);
        $second = Runner::run($agent, $state, self::options($fake));
        $this->assertSame('Done.', $second->finalOutput);
        $this->assertSame('refunded 7', $fake->request(1)['body']['tool_results'][0]['output']);
    }

    public function test_reject_tells_the_model(): void
    {
        $pay = Tool::fromCallable(fn (float $amount) => 'paid', name: 'pay', description: 'Pay.',
            needsApproval: fn (RunContext $rc, array $args) => $args['amount'] > 100);
        $fake = self::fake(self::paused(['id' => 'a1', 'tool' => 'pay', 'args' => ['amount' => 500]]), self::completed('Not paid.'));
        $agent = new Agent(name: 'A', tools: [$pay]);
        $first = Runner::run($agent, 'Pay 500', self::options($fake));
        $this->assertCount(1, $first->interruptions);
        $first->state->reject('a1', 'too much');
        Runner::run($agent, $first->state, self::options($fake));
        $this->assertStringContainsString('rejected this call: too much', $fake->request(1)['body']['tool_results'][0]['output']);
    }

    public function test_handoff(): void
    {
        $billing = new Agent(name: 'Billing', instructions: 'Handle bills.', model: 'claude-sonnet-4-5');
        $triage = new Agent(name: 'Triage', handoffs: [$billing]);
        $fake = self::fake(self::paused(['id' => 'h1', 'tool' => 'transfer_to_billing']), self::completed('Your bill is $5.'));
        $events = [];
        $result = Runner::run($triage, 'My bill?', self::options($fake, ['onEvent' => function ($e) use (&$events) {
            $events[] = $e['type'];
        }]));
        $this->assertSame($billing, $result->lastAgent);
        $next = $fake->request(1)['body']['next'];
        $this->assertSame(['Handle bills.', 'claude-sonnet-4-5'], [$next['instructions'], $next['model']]);
        $this->assertSame(['agent_updated', 'tool_call', 'handoff', 'agent_updated', 'text_delta'], $events);
    }

    public function test_structured_output_and_guardrails(): void
    {
        $fake = self::fake(self::completed('{"city": "Lagos", "days": 3}'));
        $schema = ['type' => 'object', 'properties' => ['city' => ['type' => 'string'], 'days' => ['type' => 'integer']], 'required' => ['city', 'days']];
        $result = Runner::run(new Agent(name: 'Planner', outputSchema: $schema), 'Plan', self::options($fake));
        $this->assertSame(['city' => 'Lagos', 'days' => 3], $result->finalOutput);
        $this->assertSame($schema, $fake->request(0)['body']['turn']['response_format']['json_schema']['schema']);

        $fake = self::fake();
        $noSecrets = new Guardrail('no_secrets', fn ($rc, $agent, string $input) => str_contains($input, 'password'));
        try {
            Runner::run(new Agent(name: 'A', inputGuardrails: [$noSecrets]), 'my password is x', self::options($fake));
            $this->fail('expected the guardrail to trip');
        } catch (GuardrailTripwireTriggered $e) {
            $this->assertSame('input', $e->kind);
        }
        $this->assertCount(0, $fake->history);

        $fake = self::fake(self::completed('a cat'));
        $noCats = new Guardrail('no_cats', fn ($rc, $agent, $out) => new GuardrailResult(str_contains($out, 'cat'), 'cats'));
        try {
            Runner::run(new Agent(name: 'A', outputGuardrails: [$noCats]), 'hi', self::options($fake));
            $this->fail('expected the guardrail to trip');
        } catch (GuardrailTripwireTriggered $e) {
            $this->assertSame('cats', $e->outputInfo);
        }
    }

    public function test_max_turns_errors_and_with_human(): void
    {
        $fake = self::fake(self::paused(['id' => 'a1', 'tool' => 'get_order', 'args' => ['orderId' => '1']]));
        try {
            Runner::run(new Agent(name: 'A', tools: [self::getOrder()]), '?', self::options($fake, ['maxTurns' => 1]));
            $this->fail('expected max turns');
        } catch (MaxTurnsExceededError $e) {
            $this->assertSame(1, $e->maxTurns);
        }

        $fake = new FakeCencori([FakeCencori::json(402, ['error' => ['message' => 'Out of credits', 'code' => 'insufficient_credits']])]);
        try {
            Runner::run(new Agent(name: 'A'), 'hi', self::options($fake));
            $this->fail('expected an error');
        } catch (CencoriRunError $e) {
            $this->assertSame([402, 'insufficient_credits', 'Out of credits'], [$e->status, $e->errorCode, $e->getMessage()]);
        }

        $fake = self::fake([['turn.failed', ['output' => ['error' => 'Blocked by policy']]]]);
        try {
            Runner::run(new Agent(name: 'A'), 'hi', self::options($fake));
            $this->fail('expected an error');
        } catch (CencoriRunError $e) {
            $this->assertSame('Blocked by policy', $e->getMessage());
        }

        $fake = new FakeCencori([FakeCencori::sse([['owner.handling', []]])]);
        $result = Runner::run(new Agent(name: 'A'), 'hello?', self::options($fake, ['sessionId' => 'ses_9']));
        $this->assertTrue($result->withHuman);
        $this->assertSame(['/v1/sessions/ses_9/turns'], $fake->paths());
    }

    public function test_as_tool(): void
    {
        $researcher = new Agent(name: 'Researcher', handoffDescription: 'Finds facts.');
        $lead = new Agent(name: 'Lead', tools: [$researcher->asTool()]);
        $fake = new FakeCencori([
            FakeCencori::sse(self::paused(['id' => 'a1', 'tool' => 'researcher', 'args' => ['input' => 'capital of Nigeria?']]), ['X-Cencori-Session-Id' => 'ses_1']),
            FakeCencori::sse(self::completed('Abuja'), ['X-Cencori-Session-Id' => 'ses_2']),
            FakeCencori::sse(self::completed('The capital is Abuja.')),
        ]);
        $result = Runner::run($lead, '?', self::options($fake));
        $this->assertSame('The capital is Abuja.', $result->finalOutput);
        $this->assertSame('ses_1', $fake->request(1)['body']['metadata']['parent_session_id']);
        $this->assertSame('Abuja', $fake->request(2)['body']['tool_results'][0]['output']);
    }

    public function test_validation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Agent(name: 'A', tools: [self::getOrder(), self::getOrder()]);
    }
}

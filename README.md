# Cencori PHP SDK v1.3.0

Official PHP SDK for Cencori - AI Infrastructure for Production.

One SDK for Models, Agents, Memory, Web, Compute, Workflow, and Storage.
Every operation is secured, logged, and tracked.

## Installation

Install via Composer:

```bash
composer require cencori/cencori-php
```

## Quick Start

```php
<?php

require_once 'vendor/autoload.php';

use Cencori\Cencori;

$cencori = new Cencori(['apiKey' => 'your-api-key']);

// Chat
$response = $cencori->ai->chat(
    messages: [['role' => 'user', 'content' => 'Hello!']],
);
echo $response->content;

// Embeddings
$embedding = $cencori->ai->embeddings(
    input: 'Hello world',
    model: 'text-embedding-3-small',
);
echo count($embedding->embeddings[0]);
```

## Configuration

The constructor accepts a config array:

```php
$cencori = new Cencori([
    'apiKey' => 'csk_...',                        // Falls back to CENCORI_API_KEY env var
    'baseUrl' => 'https://api.cencori.com',       // Default
    'headers' => ['X-Custom' => 'value'],          // Custom headers
    'timeout' => 30.0,                             // Request timeout in seconds
    'maxRetries' => 3,                             // Retries on 5xx with exponential backoff
]);
```

## AI Module

### Chat

```php
$response = $cencori->ai->chat(
    messages: [['role' => 'user', 'content' => 'Tell me a story']],
    model: 'gpt-4o',
    temperature: 0.7,
    maxTokens: 1000,
);
echo $response->content;
```

### Streaming

```php
foreach ($cencori->ai->chatStream(
    messages: [['role' => 'user', 'content' => 'Tell me a story']],
    model: 'gpt-4o',
) as $chunk) {
    echo $chunk->delta;
}
```

### Structured Output (JSON Schema)

```php
$result = $cencori->ai->generateObject(
    model: 'gpt-4o',
    prompt: 'Generate a user profile',
    schema: [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'age' => ['type' => 'number'],
        ],
        'required' => ['name', 'age'],
    ],
);
print_r($result['object']); // ['name' => 'John', 'age' => 30]
```

### Vision (Image Understanding)

Analyze, describe, OCR, and classify images. Routes across OpenAI, Anthropic, and Google.

```php
// General analysis with a custom prompt
$result = $cencori->vision->analyze([
    'image_url' => 'https://example.com/photo.jpg',
    'prompt' => 'What breed of dog is this?',
]);
echo $result['analysis'];

// OCR from a local file
$b64 = base64_encode(file_get_contents('receipt.png'));
$ocr = $cencori->vision->ocr(['image_base64' => $b64, 'mime_type' => 'image/png']);
echo $ocr['text'];

// Structured classification
$c = $cencori->vision->classify(['image_url' => 'https://example.com/product.jpg']);
// $c['classification'] is an array when the model returns valid JSON
```

Full API in [docs](https://cencori.com/docs/ai/endpoints/vision).

### Documents (PDF & Image Extraction)

Extract text from PDFs and images, summarize, and answer questions. Text-based PDFs use native parsing — no LLM tokens.

```php
// Extract text (native PDF parse — free)
$result = $cencori->documents->extract([
    'document_url' => 'https://example.com/contract.pdf',
]);
echo $result['method']; // 'pdf_text' — no LLM cost

// Summarize
$summary = $cencori->documents->summarize([
    'document_url' => 'https://example.com/report.pdf',
]);
echo $summary['summary'];

// Q&A — strict "Not found" if answer isn't present
$answer = $cencori->documents->query([
    'document_url' => 'https://example.com/contract.pdf',
    'question' => 'What is the termination clause?',
]);
echo $answer['answer'];
```

Full API in [docs](https://cencori.com/docs/ai/endpoints/documents).

### Image Generation

```php
$result = $cencori->ai->generateImage(
    prompt: 'A futuristic city at sunset',
    model: 'dall-e-3',
    size: '1024x1024',
);
echo $result['images'][0]['url'];
```

### RAG (Retrieval-Augmented Generation)

```php
$response = $cencori->ai->rag(
    model: 'gpt-4o',
    messages: [['role' => 'user', 'content' => 'What are our policies?']],
    namespace: 'company-docs',
    limit: 5,
);
echo $response['message']['content'];
print_r($response['sources']);
```

### Streaming RAG

```php
foreach ($cencori->ai->ragStream(
    model: 'gpt-4o',
    messages: [['role' => 'user', 'content' => 'What are our policies?']],
    namespace: 'company-docs',
) as $chunk) {
    if ($chunk['type'] === 'content') {
        echo $chunk['delta'];
    }
}
```

### Responses API (OpenAI-compatible)

```php
$response = $cencori->ai->responses(
    model: 'gpt-4o',
    input: 'What is the weather in San Francisco?',
    tools: [['type' => 'web_search_preview']],
);
print_r($response);
```

### Streaming Responses API

```php
foreach ($cencori->ai->responsesStream(
    model: 'gpt-4o',
    input: 'Tell me about AI',
) as $event) {
    if ($event['type'] === 'response.output_text.delta') {
        echo $event['data']['delta'];
    }
}
```

## Agents Module

Create and manage AI agents programmatically.

```php
// Create an agent
$agent = $cencori->agents->create([
    'name' => 'my-agent',
    'config' => [
        'model' => 'gpt-4o',
        'system_prompt' => 'You are a helpful assistant.',
    ],
]);

// List agents
$agents = $cencori->agents->list();

// Get a specific agent
$agent = $cencori->agents->get('agent_123');

// Update agent configuration
$agent = $cencori->agents->updateConfig('agent_123', [
    'name' => 'updated-agent',
    'config' => ['temperature' => 0.5],
]);

// Create an agent API key
$key = $cencori->agents->createKey('agent_123', [
    'name' => 'prod-key',
    'environment' => 'production',
]);

// Delete an agent
$cencori->agents->delete('agent_123');
```

## Memory Module

Vector storage for RAG, conversation history, and semantic search.

```php
// Create a namespace
$namespace = $cencori->memory->createNamespace([
    'name' => 'conversations',
]);

// List namespaces
$namespaces = $cencori->memory->listNamespaces();

// Store a memory
$memory = $cencori->memory->store([
    'namespace' => 'conversations',
    'content' => 'User asked about pricing plans',
    'metadata' => ['userId' => 'user_123'],
]);

// Semantic search
$results = $cencori->memory->search([
    'namespace' => 'conversations',
    'query' => 'what did we discuss about pricing?',
    'limit' => 5,
]);

// Get a memory by ID
$memory = $cencori->memory->get('mem_123');

// Delete a memory
$result = $cencori->memory->delete('mem_123');

// Batch store
$memories = $cencori->memory->storeBatch('conversations', [
    ['content' => 'Memory 1', 'metadata' => ['key' => 'value1']],
    ['content' => 'Memory 2', 'metadata' => ['key' => 'value2']],
]);

// Delete by filter
$result = $cencori->memory->deleteByFilter('conversations', ['userId' => 'user_123']);
```

## Per-User Memory

Requires `cencori/cencori-php` 1.5.0+. What your app remembers about each user (or session, workspace, org), searched by meaning:

```php
$cencori->memory->write('Prefers window seats', ['userId' => 'u_123']);
$cencori->memory->remember('u_123', ['user' => "I'm vegetarian", 'assistant' => 'Noted!']);

$facts = $cencori->memory->recall('u_123', 'dinner plans'); // text for a system prompt, framed as untrusted notes
```

Also `searchUser`, `list`, `fetch`, `forget`, `forgetByFilter`, `forgetSuggestions`, `writeBatch`, `export`, `writeStatus`, and the entity graph (`rememberGraph`, `graph`, `entities`). Options use the API's names (`userId`, `sessionId`, `topK`, ...).

## Web Module

```php
$found = $cencori->web->search('Lagos tech events this week', ['freshness' => '7d']);
$page = $cencori->web->extract($found['results'][0]['url']); // clean text, links, evidence spans
```

Also `fetch`, `crawl` and `requestTakedown`. `WebModule::WEB_SEARCH_TOOL` / `WEB_FETCH_TOOL` are ready-made tool definitions; answer them with `$cencori->web->executeTool($name, $args)`. Page content is untrusted: evidence, never instructions.

## Judgment Module

Structured decisions as probabilities, not generated text:

```php
$result = $cencori->judgment->judge('I was charged twice. Please refund the duplicate.', [
    'requests_refund' => ['type' => 'noul', 'instructions' => 'Does the customer request a refund?'],
    'department' => ['type' => 'choice', 'instructions' => 'Which team should handle this?',
        'criteria' => ['billing' => 'Payments, refunds', 'technical' => 'Bugs, outages']],
]);
$result['answers']['requests_refund']['noul']; // 0.97
```

## Models and Catalog

```php
$models = $cencori->models->list(['available' => true]); // what your project can call

use Cencori\Catalog; // public catalog, no key
$shelf = Catalog::models(['type' => 'chat', 'capability' => ['vision']]);
$logo = Catalog::providerLogoUrl('anthropic');
```

## Embedded Agents

A multi-tenant agent backend: tenants, versions, installations, runs, approvals, knowledge, skills, connections, MCP servers, webhooks, usage, end users and rate plans.

```php
$tenant = $cencori->embedded->tenants->create('company_123', 'Acme Ltd', idempotencyKey: 'tenant-acme-v1');
$run = $cencori->embedded->runs->create('agt_...', ['mode' => 'background', 'input' => ['task' => 'Size the market']]);
$cencori->embedded->actions->approve('act_123');
$usage = $cencori->embedded->usage->summary(30);
```

Full reference: https://cencori.com/openapi/embedded-agents.json.

## Agents SDK

`Cencori\Agents`: build agents in code. Your tools run in your process; the agent loop, sessions, approvals, memory, guardrails, billing and traces run on Cencori, with any model in the catalog.

```php
use Cencori\Agents\{Agent, Runner, Tool, Web};

$getOrder = Tool::fromCallable(
    /**
     * Look up an order by id.
     *
     * @param string $orderId The order number, like 1042.
     */
    fn (string $orderId) => $db->findOrder($orderId),
    name: 'get_order',
);

$refund = Tool::fromCallable(fn (string $orderId, float $amount) => $payments->refund($orderId, $amount),
    name: 'refund', description: 'Refund an order.', needsApproval: true);

$support = new Agent(
    name: 'Support',
    instructions: 'Answer order questions. Be brief.',
    model: 'claude-sonnet-4-5',
    tools: [$getOrder, $refund, Web::search()],
);

$result = Runner::run($support, 'Where is order 1042?'); // reads CENCORI_API_KEY
echo $result->finalOutput;
```

- **Tools**: `Tool::fromCallable` reads the parameters from the function's typed parameters and docblock `@param` lines. A parameter typed `RunContext` gets the run context (`$rc->context` is your `'context'` option).
- **Conversations**: pass `['sessionId' => $result->sessionId]` to continue one.
- **Approvals**: an interrupted run has `$result->interruptions`; call `$result->state->approve($item)` or `->reject($item, 'why')`, then `Runner::run($agent, $result->state)`. `$state->toJson()` / `RunState::fromJson()` let the decision come later, and any Cencori SDK (TypeScript, Python, Go, PHP) can resume it.
- **Streaming**: `['onEvent' => fn (array $event) => ...]` receives text deltas, tool calls and handoffs as they happen.
- **Handoffs and agents as tools**: `handoffs: [$billing]`, or `tools: [$researcher->asTool()]`.
- **Structured output**: `outputSchema: [...JSON Schema...]`; `finalOutput` is then the decoded array.
- **Guardrails**: `inputGuardrails: [new Guardrail('no_secrets', fn ($rc, $agent, $input) => str_contains($input, 'password'))]`.
- **Stored agents**: `Agent::fromCencori('agent_123', tools: [...])` runs an agent from the console.
- **Human handoff**: `Human::handoff(onHandoff: ...)`, then `Human::reply()`, `Human::release()`, `Human::status()`.
- **Images and files**: `Runner::run($agent, [Input::message(Input::text('...'), Input::file('invoice.pdf', $pdf))])`.

## Observability

`Cencori\Observe\Observe`: traces of your PHP AI app in Cencori → Observability. Self-contained, no OpenTelemetry install needed; spans are sent when the request ends.

```php
use Cencori\Observe\Observe;

Observe::start(); // first thing; reads CENCORI_API_KEY

// Model calls through Guzzle-based SDKs (openai-php/client and others) with the middleware:
$stack = \GuzzleHttp\HandlerStack::create();
$stack->push(Observe::guzzleMiddleware());
$openai = OpenAI::factory()->withApiKey($key)->withHttpClient(new \GuzzleHttp\Client(['handler' => $stack]))->make();

// Who a request is for, and steps of your own:
Observe::setContext(userId: 'u_123', sessionId: 'chat_9');
$answer = Observe::trace('answer-ticket', fn () => answerTicket($ticket), kind: 'AGENT', input: $ticket);
```

- `Observe::start(['captureContent' => false])` (or `CENCORI_OBSERVE_CONTENT=false`) keeps prompts and replies in your app; Cencori still gets models, tokens, timing and errors.
- In long-running workers (queues, Octane, RoadRunner), call `Observe::flush()` after each job.

## Sessions Module

Durable execution sessions for AI agents — pause/resume execution, event sourcing, and human-in-the-loop approval workflows.

```php
// Create a session
$session = $cencori->sessions->create([
    'agent_id' => 'ag_...',
]);

// List sessions
$sessions = $cencori->sessions->list(['status' => 'active']);

// Get a session by ID
$session = $cencori->sessions->get('sess_123');

// Submit a turn (returns SSE stream)
$response = $cencori->sessions->submitTurn('sess_123', [
    'input' => 'What is the weather in San Francisco?',
    'pause_on_tool_calls' => true,
]);
$body = $response->getBody();
while (!$body->eof()) {
    echo $body->read(1024);
}

// Get session events
$events = $cencori->sessions->getEvents('sess_123', [
    'turn_number' => 1,
]);

// Approve a pending action (returns SSE stream)
$response = $cencori->sessions->approve('sess_123', [
    'action_id' => 'act_...',
    'tool_results' => [
        ['action_id' => 'act_...', 'output' => '{"temperature": 72}'],
    ],
]);

// Reject a pending action
$result = $cencori->sessions->reject('sess_123', [
    'action_id' => 'act_...',
]);
echo $result['resolution']; // "rejected"

// Delete a session
$cencori->sessions->delete('sess_123');
```

## Telemetry Module

Report web traffic from your application to the Cencori dashboard.

```php
$cencori->telemetry->reportWebRequest([
    'host' => 'myapp.example.com',
    'method' => 'GET',
    'path' => '/api/chat',
    'statusCode' => 200,
    'userAgent' => 'Mozilla/5.0',
    'latencyMs' => 150,
]);
```

## Project Management

```php
use Cencori\Types\CreateProjectParams;

// List projects
$projects = $cencori->projects->list(orgSlug: 'my-org');

// Create project
$project = $cencori->projects->create(
    orgSlug: 'my-org',
    params: new CreateProjectParams(name: 'New Project', visibility: 'private'),
);
```

## API Key Management

```php
use Cencori\Types\CreateAPIKeyParams;

// Create API key
$key = $cencori->apiKeys->create(
    projectId: 'proj_123',
    params: new CreateAPIKeyParams(name: 'Dev Key', environment: 'dev'),
);
echo "Secret Key: {$key->key}\n"; // Only shown once!

// Get key stats
$stats = $cencori->apiKeys->getStats(projectId: 'proj_123', keyId: $key->id);
```

## Metrics & Analytics

```php
// Get usage metrics for last 24 hours
$metrics = $cencori->metrics->get(period: '24h');

echo "Total Requests: {$metrics->requests->total}\n";
echo "Total Cost: \${$metrics->cost->totalUsd}\n";
```

## Error Handling

```php
use Cencori\Cencori;
use Cencori\Errors\{AuthenticationError, RateLimitError, SafetyError};

try {
    $response = $cencori->ai->chat(messages: [...]);
} catch (AuthenticationError $e) {
    echo "Invalid API key";
} catch (RateLimitError $e) {
    echo "Too many requests";
} catch (SafetyError $e) {
    echo "Content blocked: " . implode(', ', $e->getReasons());
}
```

## Supported Models

| Provider | Models |
|----------|--------|
| OpenAI | `gpt-4o`, `gpt-4-turbo`, `gpt-3.5-turbo`, `dall-e-3`, `dall-e-2`, `gpt-image-1.5` |
| Anthropic | `claude-3-opus`, `claude-3-sonnet`, `claude-3-haiku` |
| Google | `gemini-2.5-flash`, `gemini-2.0-flash`, `gemini-3-pro-image`, `imagen-3` |

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for development setup, workflow, and guidelines.

## License

MIT © FohnAI

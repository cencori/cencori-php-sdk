<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

use Cencori\ModelsModule;

/**
 * Embedded Agents: a multi-tenant agent backend. Results are the API's JSON;
 * full reference: https://cencori.com/openapi/embedded-agents.json.
 *
 * @example
 * $tenant = $cencori->embedded->tenants->create('company_123', 'Acme Ltd', idempotencyKey: 'tenant-acme-v1');
 * $run = $cencori->embedded->runs->create('agt_...', ['mode' => 'background', 'input' => []]);
 * $cencori->embedded->actions->approve('act_123');
 */
class EmbeddedModule
{
    public TenantsService $tenants;
    public RunsService $runs;
    public ActionsService $actions;
    public KnowledgeService $knowledge;
    public SkillsService $skills;
    public UsageService $usage;
    public ClientTokensService $clientTokens;
    public ModelsModule $models;
    public ProviderConnectionsService $providerConnections;
    public AgentVersionsService $agentVersions;
    public InstallationsService $installations;
    public ConnectionsService $connections;
    public McpServersService $mcpServers;
    public MarketplaceService $marketplace;
    public WebhooksService $webhooks;
    public EndUsersService $endUsers;
    public RatePlansService $ratePlans;

    public function __construct(Cencori $client, ModelsModule $models)
    {
        $this->tenants = new TenantsService($client);
        $this->runs = new RunsService($client);
        $this->actions = new ActionsService($client);
        $this->knowledge = new KnowledgeService($client);
        $this->skills = new SkillsService($client);
        $this->usage = new UsageService($client);
        $this->clientTokens = new ClientTokensService($client);
        $this->models = $models;
        $this->providerConnections = new ProviderConnectionsService($client);
        $this->agentVersions = new AgentVersionsService($client);
        $this->installations = new InstallationsService($client);
        $this->connections = new ConnectionsService($client);
        $this->mcpServers = new McpServersService($client);
        $this->marketplace = new MarketplaceService($client);
        $this->webhooks = new WebhooksService($client);
        $this->endUsers = new EndUsersService($client);
        $this->ratePlans = new RatePlansService($client);
    }
}

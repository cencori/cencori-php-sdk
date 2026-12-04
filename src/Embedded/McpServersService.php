<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** MCP servers agents can use. */
class McpServersService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** List registered servers. */
    public function list(?string $tenantId = null): array
    {
        return $this->call('GET', '/v1/mcp/servers' . self::qs(['tenant_id' => $tenantId]));
    }

    /** Get a server. */
    public function get(string $serverId): array
    {
        return $this->call('GET', '/v1/mcp/servers/' . self::seg($serverId));
    }

    /** Register a server. */
    public function register(string $name, string $url, array $fields = []): array
    {
        return $this->call('POST', '/v1/mcp/servers', ['name' => $name, 'url' => $url] + $fields);
    }

    /** Update a server. */
    public function update(string $serverId, array $fields): array
    {
        return $this->call('PATCH', '/v1/mcp/servers/' . self::seg($serverId), $fields);
    }

    /** Delete a server. */
    public function remove(string $serverId): array
    {
        return $this->call('DELETE', '/v1/mcp/servers/' . self::seg($serverId));
    }

    /** Test a server. */
    public function test(string $serverId): array
    {
        return $this->call('POST', '/v1/mcp/servers/' . self::seg($serverId) . '/test', []);
    }

    /** A server's tools. */
    public function tools(string $serverId): array
    {
        return $this->call('GET', '/v1/mcp/servers/' . self::seg($serverId) . '/tools');
    }

    /** Re-read a server's tools. */
    public function refreshTools(string $serverId): array
    {
        return $this->call('POST', '/v1/mcp/servers/' . self::seg($serverId) . '/refresh-tools', []);
    }
}

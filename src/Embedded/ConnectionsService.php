<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Connections to apps (Gmail, ...) agents can use. */
class ConnectionsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** The apps you can connect. */
    public function listConnectors(): array
    {
        return $this->call('GET', '/v1/connectors');
    }

    /** One connector. */
    public function getConnector(string $connectorId): array
    {
        return $this->call('GET', '/v1/connectors/' . self::seg($connectorId));
    }

    /** Create a connection. */
    public function create(string $connector = 'gmail', array $fields = []): array
    {
        return $this->call('POST', '/v1/connections', ['connector' => $connector] + $fields);
    }

    /** List connections (never their secrets). */
    public function list(?string $tenantId = null): array
    {
        return $this->call('GET', '/v1/connections' . self::qs(['tenant_id' => $tenantId]));
    }

    /** Get a connection. */
    public function get(string $connectionId): array
    {
        return $this->call('GET', '/v1/connections/' . self::seg($connectionId));
    }

    /** Update a connection. */
    public function update(string $connectionId, array $fields): array
    {
        return $this->call('PATCH', '/v1/connections/' . self::seg($connectionId), $fields);
    }

    /** Delete a connection. */
    public function remove(string $connectionId): array
    {
        return $this->call('DELETE', '/v1/connections/' . self::seg($connectionId));
    }

    /** Start or complete authorization. */
    public function authorize(string $connectionId, array $fields = []): array
    {
        return $this->call('POST', '/v1/connections/' . self::seg($connectionId) . '/authorize', $fields);
    }

    /** Test a connection. */
    public function test(string $connectionId): array
    {
        return $this->call('POST', '/v1/connections/' . self::seg($connectionId) . '/test', []);
    }

    /** Refresh credentials. */
    public function refresh(string $connectionId): array
    {
        return $this->call('POST', '/v1/connections/' . self::seg($connectionId) . '/refresh', []);
    }
}

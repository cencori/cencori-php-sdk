<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Webhooks and their deliveries. */
class WebhooksService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Create a webhook. */
    public function create(string $name, string $url, array $events = ['run.completed']): array
    {
        return $this->call('POST', '/v1/webhooks', ['name' => $name, 'url' => $url, 'events' => $events]);
    }

    /** List webhooks. */
    public function list(): array
    {
        return $this->call('GET', '/v1/webhooks');
    }

    /** Update a webhook. */
    public function update(string $webhookId, array $fields): array
    {
        return $this->call('PATCH', '/v1/webhooks/' . self::seg($webhookId), $fields);
    }

    /** Delete a webhook. */
    public function remove(string $webhookId): array
    {
        return $this->call('DELETE', '/v1/webhooks/' . self::seg($webhookId));
    }

    /** The delivery log. */
    public function deliveries(): array
    {
        return $this->call('GET', '/v1/webhook-deliveries');
    }

    /** Send a delivery again. */
    public function replay(string $deliveryId): array
    {
        return $this->call('POST', '/v1/webhook-deliveries/' . self::seg($deliveryId) . '/replay', []);
    }
}

<?php

namespace Cencori;

/**
 * The models your project can call, with availability and pricing.
 *
 * @example $models = $cencori->models->list(['available' => true, 'provider' => 'anthropic']);
 */
class ModelsModule
{
    public function __construct(private Cencori $client)
    {
    }

    /** Options: provider, type, available, source, connection_id, limit, cursor. */
    public function list(array $options = []): array
    {
        $options = array_filter($options, fn ($v) => $v !== null && $v !== '');
        $options = array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $options);
        $query = $options ? '?' . http_build_query($options, '', '&', PHP_QUERY_RFC3986) : '';
        return $this->client->request('/v1/models' . $query, 'GET');
    }
}

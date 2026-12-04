<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Knowledge bases. */
class KnowledgeService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Create a knowledge base. */
    public function createBase(string $name, array $fields = []): array
    {
        return $this->call('POST', '/v1/knowledge-bases', ['name' => $name] + $fields);
    }

    /** Get a knowledge base. */
    public function getBase(string $kbId): array
    {
        return $this->call('GET', '/v1/knowledge-bases/' . self::seg($kbId));
    }

    /** Update a knowledge base. */
    public function updateBase(string $kbId, array $fields): array
    {
        return $this->call('PATCH', '/v1/knowledge-bases/' . self::seg($kbId), $fields);
    }

    /** Add text to a knowledge base. */
    public function addInlineSource(string $kbId, string $text, array $metadata = []): array
    {
        return $this->call('POST', '/v1/knowledge-bases/' . self::seg($kbId) . '/sources', ['text' => $text, 'metadata' => $metadata ?: new \stdClass()]);
    }

    /** Search (filtered by grants), with chunk citations. */
    public function search(string $kbId, string $query, int $topK = 5, ?string $installationId = null): array
    {
        $body = ['query' => $query, 'top_k' => $topK];
        if ($installationId !== null) {
            $body['installation_id'] = $installationId;
        }
        return $this->call('POST', '/v1/knowledge-bases/' . self::seg($kbId) . '/search', $body);
    }

    /** Give a subject (e.g. an installation) access. */
    public function grant(string $kbId, string $subjectType, string $subjectId): array
    {
        return $this->call('POST', '/v1/knowledge-bases/' . self::seg($kbId) . '/grants', ['subject_type' => $subjectType, 'subject_id' => $subjectId]);
    }

    /** A knowledge base's sources. */
    public function listSources(string $kbId): array
    {
        return $this->call('GET', '/v1/knowledge-bases/' . self::seg($kbId) . '/sources');
    }

    /** Re-sync a source, optionally replacing its text. */
    public function syncSource(string $kbId, string $sourceId, ?string $text = null): array
    {
        return $this->call('POST', '/v1/knowledge-bases/' . self::seg($kbId) . '/sources/' . self::seg($sourceId) . '/sync', $text !== null ? ['text' => $text] : []);
    }
}

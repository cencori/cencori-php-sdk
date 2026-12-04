<?php

namespace Cencori\Embedded;

use Cencori\Cencori;

/** Skills, their versions, and imports. */
class SkillsService
{
    use Requests;

    public function __construct(private Cencori $client)
    {
    }

    /** Create a skill. */
    public function create(string $name, array $fields = []): array
    {
        return $this->call('POST', '/v1/skills', ['name' => $name] + $fields);
    }

    /** List skills. */
    public function list(?string $visibility = null): array
    {
        return $this->call('GET', '/v1/skills' . self::qs(['visibility' => $visibility]));
    }

    /** Get a skill. */
    public function get(string $skillId): array
    {
        return $this->call('GET', '/v1/skills/' . self::seg($skillId));
    }

    /** Update a skill. */
    public function update(string $skillId, array $fields): array
    {
        return $this->call('PATCH', '/v1/skills/' . self::seg($skillId), $fields);
    }

    /** A skill's versions. */
    public function listVersions(string $skillId): array
    {
        return $this->call('GET', '/v1/skills/' . self::seg($skillId) . '/versions');
    }

    /** One version of a skill. */
    public function getVersion(string $skillId, string $version): array
    {
        return $this->call('GET', '/v1/skills/' . self::seg($skillId) . '/versions/' . self::seg($version));
    }

    /** Draft a version; scan findings come attached. */
    public function createVersion(string $skillId, string $version, ?string $content = null, ?array $files = null): array
    {
        $body = ['version' => $version];
        if ($content !== null) {
            $body['content'] = $content;
        }
        if ($files !== null) {
            $body['files'] = $files;
        }
        return $this->call('POST', '/v1/skills/' . self::seg($skillId) . '/versions', $body);
    }

    /** Publish a version (blocked while scan findings are blocking). */
    public function publishVersion(string $skillId, string $version, ?string $reviewedBy = null): array
    {
        return $this->call('POST', '/v1/skills/' . self::seg($skillId) . '/versions/' . self::seg($version) . '/publish', $reviewedBy !== null ? ['reviewed_by' => $reviewedBy] : []);
    }

    /** Deprecate a version. */
    public function deprecateVersion(string $skillId, string $version): array
    {
        return $this->call('POST', '/v1/skills/' . self::seg($skillId) . '/versions/' . self::seg($version) . '/deprecate', []);
    }

    /** Stage an import from exactly one of a URL, a repository or text. */
    public function stageImport(?string $url = null, ?string $repository = null, ?string $text = null): array
    {
        return $this->call('POST', '/v1/skill-imports', array_filter(['url' => $url, 'repository' => $repository, 'text' => $text], fn ($v) => $v !== null));
    }

    /** A staged import with its findings. */
    public function getImport(string $importId): array
    {
        return $this->call('GET', '/v1/skill-imports/' . self::seg($importId));
    }

    /** Publish a staged import as a new skill or a version of one. */
    public function publishImport(string $importId, ?string $name = null, ?string $skillId = null, string $version = '1.0.0'): array
    {
        $body = ['version' => $version];
        if ($name !== null) {
            $body['name'] = $name;
        }
        if ($skillId !== null) {
            $body['skill_id'] = $skillId;
        }
        return $this->call('POST', '/v1/skill-imports/' . self::seg($importId) . '/publish', $body);
    }
}

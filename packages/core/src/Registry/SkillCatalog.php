<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Registry;

use JsonException;

/**
 * @phpstan-type Skill array{id: string, version: int, title: array<array-key, string>, mode: string, source_types: list<mixed>, ...<string, mixed>}
 *
 * Loads and validates declarative assistant skill manifests (AI07).
 *
 * Invalid, duplicate-ID, unknown-source-type, or unsupported-version manifests
 * are disabled before publication and never expand runtime capabilities.
 */
final class SkillCatalog
{
    public const int SUPPORTED_VERSION = 1;

    /** @var list<string> */
    public const array ALLOWED_SOURCE_TYPES = [
        'document',
        'spreadsheet',
        'table',
    ];

    /** @var list<string> */
    public const array ALLOWED_MODES = [
        'read_only',
        'draft',
    ];

    /** @var array<string, Skill> */
    private array $skills = [];

    /** @var list<array{id: string, reason: string, file: string}> */
    private array $disabled = [];

    /**
     * @param  string|null  $directory  Directory containing *.json skill manifests.
     * @param  list<string>|null  $allowedCommands  Optional allowlist of host/profile commands.
     */
    public function __construct(
        ?string $directory = null,
        private readonly ?array $allowedCommands = null,
    ) {
        $dir = $directory ?? dirname(__DIR__, 2).'/resources/skills';
        $this->loadDirectory($dir);
    }

    /**
     * Load from an explicit list of decoded manifests (useful for tests).
     *
     * @param  list<array<string, mixed>>  $manifests
     * @param  list<string>|null  $allowedCommands
     */
    public static function fromManifests(array $manifests, ?array $allowedCommands = null): self
    {
        $catalog = new self('/__nonexistent_vaulter_skills_dir__', $allowedCommands);
        foreach ($manifests as $index => $manifest) {
            $catalog->registerManifest($manifest, 'manifest#'.$index);
        }

        return $catalog;
    }

    /**
     * @return list<Skill>
     */
    public function all(): array
    {
        $skills = array_values($this->skills);
        usort($skills, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $skills;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->skills[$id] ?? null;
    }

    /**
     * @return list<array{id: string, reason: string, file: string}>
     */
    public function disabled(): array
    {
        return $this->disabled;
    }

    /**
     * Return skills usable with the given allowed commands.
     * If a draft skill requires commands not granted, it is omitted unless read_only.
     *
     * @param  list<string>  $availableCommands
     * @return list<Skill>
     */
    public function availableForCommands(array $availableCommands): array
    {
        $result = [];
        foreach ($this->all() as $skill) {
            /** @var list<string> $required */
            $required = $skill['required_commands'] ?? [];
            $missing = array_diff($required, $availableCommands);
            if ($missing === []) {
                $result[] = $skill;
            }
        }

        return $result;
    }

    /**
     * Return skills compatible with a given source type.
     *
     * @return list<Skill>
     */
    public function forSourceType(string $sourceType): array
    {
        if (! in_array($sourceType, self::ALLOWED_SOURCE_TYPES, true)) {
            return [];
        }

        return array_values(array_filter(
            $this->all(),
            static fn (array $skill): bool => in_array($sourceType, $skill['source_types'], true),
        ));
    }

    private function loadDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $files = glob($directory.'/*.json');
        if ($files === false) {
            return;
        }

        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                $this->disabled[] = [
                    'id' => basename($file, '.json'),
                    'reason' => 'unreadable_manifest',
                    'file' => basename($file),
                ];

                continue;
            }

            try {
                $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->disabled[] = [
                    'id' => basename($file, '.json'),
                    'reason' => 'invalid_json',
                    'file' => basename($file),
                ];

                continue;
            }

            if (! is_array($decoded)) {
                $this->disabled[] = [
                    'id' => basename($file, '.json'),
                    'reason' => 'invalid_manifest_format',
                    'file' => basename($file),
                ];

                continue;
            }

            $this->registerManifest($decoded, basename($file));
        }
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     */
    private function registerManifest(array $manifest, string $source): void
    {
        $id = isset($manifest['id']) && is_string($manifest['id']) ? trim($manifest['id']) : '';
        if ($id === '' || preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $id) !== 1) {
            $this->disabled[] = [
                'id' => $id !== '' ? $id : $source,
                'reason' => 'invalid_id',
                'file' => $source,
            ];

            return;
        }

        if (isset($this->skills[$id])) {
            $this->disabled[] = [
                'id' => $id,
                'reason' => 'duplicate_id',
                'file' => $source,
            ];

            return;
        }

        $version = $manifest['version'] ?? null;
        if (! is_int($version) || $version !== self::SUPPORTED_VERSION) {
            $this->disabled[] = [
                'id' => $id,
                'reason' => 'unsupported_version',
                'file' => $source,
            ];

            return;
        }

        $title = $manifest['title'] ?? null;
        if (! is_array($title) || $title === [] || array_filter($title, is_string(...)) !== $title) {
            $this->disabled[] = [
                'id' => $id,
                'reason' => 'missing_title',
                'file' => $source,
            ];

            return;
        }

        $sourceTypes = $manifest['source_types'] ?? null;
        if (! is_array($sourceTypes) || $sourceTypes === []) {
            $this->disabled[] = [
                'id' => $id,
                'reason' => 'missing_source_types',
                'file' => $source,
            ];

            return;
        }

        foreach ($sourceTypes as $type) {
            if (! is_string($type) || ! in_array($type, self::ALLOWED_SOURCE_TYPES, true)) {
                $this->disabled[] = [
                    'id' => $id,
                    'reason' => 'unknown_source_type',
                    'file' => $source,
                ];

                return;
            }
        }

        $selectors = $manifest['allowed_selectors'] ?? null;
        if (! is_array($selectors) || $selectors === []) {
            $this->disabled[] = [
                'id' => $id,
                'reason' => 'missing_selectors',
                'file' => $source,
            ];

            return;
        }

        $requiredCommands = $manifest['required_commands'] ?? [];
        if (! is_array($requiredCommands)) {
            $this->disabled[] = [
                'id' => $id,
                'reason' => 'invalid_required_commands',
                'file' => $source,
            ];

            return;
        }

        foreach ($requiredCommands as $command) {
            if (! is_string($command) || $command === '') {
                $this->disabled[] = [
                    'id' => $id,
                    'reason' => 'invalid_required_commands',
                    'file' => $source,
                ];

                return;
            }
            if ($this->allowedCommands !== null && ! in_array($command, $this->allowedCommands, true)) {
                $this->disabled[] = [
                    'id' => $id,
                    'reason' => 'disallowed_command',
                    'file' => $source,
                ];

                return;
            }
        }

        $mode = $manifest['mode'] ?? 'read_only';
        if (! is_string($mode) || ! in_array($mode, self::ALLOWED_MODES, true)) {
            $this->disabled[] = [
                'id' => $id,
                'reason' => 'invalid_mode',
                'file' => $source,
            ];

            return;
        }

        $this->skills[$id] = [
            'id' => $id,
            'version' => $version,
            'title' => $title,
            'description' => is_string($manifest['description'] ?? null) ? $manifest['description'] : '',
            'source_types' => array_values($sourceTypes),
            'allowed_selectors' => array_values($selectors),
            'required_commands' => array_values($requiredCommands),
            'mode' => $mode,
            'expected_results' => is_array($manifest['expected_results'] ?? null) ? array_values($manifest['expected_results']) : [],
            'limits' => is_array($manifest['limits'] ?? null) ? $manifest['limits'] : [],
        ];
    }
}

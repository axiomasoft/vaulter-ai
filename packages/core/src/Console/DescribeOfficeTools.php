<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Console;

use Illuminate\Console\Command;
use Override;
use Vaulter\Ai\Core\Registry\SkillCatalog;

/**
 * Lists validated declarative assistant skills and optionally checks a source type (AI07).
 * Rejects local filesystem paths and arbitrary URLs as sources.
 */
final class DescribeOfficeTools extends Command
{
    #[Override]
    protected $signature = 'vaulter:ai:describe
        {--source= : Optional source type to filter skills (document, spreadsheet, table)}
        {--json : Output as JSON}';

    #[Override]
    protected $description = 'Describe validated Vaulter AI assistant skills and CLI help';

    public function handle(SkillCatalog $skills): int
    {
        $source = $this->option('source');
        if (is_string($source) && $source !== '') {
            if (self::isDisallowedSource($source)) {
                $this->error('Source must be a known logical type (document, spreadsheet, table), not a local path or URL.');

                return self::FAILURE;
            }
            if (! in_array($source, SkillCatalog::ALLOWED_SOURCE_TYPES, true)) {
                $this->error('Unknown source type: '.$source);

                return self::FAILURE;
            }
            $list = $skills->forSourceType($source);
        } else {
            $list = $skills->all();
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'skills' => $list,
                'disabled' => $skills->disabled(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        foreach ($list as $skill) {
            $this->line(sprintf(
                '%s@%d [%s] %s',
                $skill['id'],
                $skill['version'],
                $skill['mode'],
                $skill['title']['ru'] ?? $skill['title']['en'] ?? $skill['id'],
            ));
        }

        foreach ($skills->disabled() as $disabled) {
            $this->warn(sprintf('disabled: %s (%s)', $disabled['id'], $disabled['reason']));
        }

        return self::SUCCESS;
    }

    public static function isDisallowedSource(string $source): bool
    {
        $trimmed = trim($source);
        if ($trimmed === '') {
            return false;
        }

        return str_contains($trimmed, '://')
            || str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, './')
            || str_starts_with($trimmed, '../')
            || str_contains($trimmed, '\\');
    }
}

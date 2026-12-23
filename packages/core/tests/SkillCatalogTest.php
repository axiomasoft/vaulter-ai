<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Tests;

use Vaulter\Ai\Core\Console\DescribeOfficeTools;
use Vaulter\Ai\Core\Registry\SkillCatalog;

test('SkillCatalog loads the 4 bundled declarative skills', function (): void {
    $catalog = new SkillCatalog;

    $ids = array_column($catalog->all(), 'id');
    expect($ids)->toBe(['duplicates', 'estimate', 'formula', 'selection'])
        ->and($catalog->disabled())->toBe([]);
});

test('SkillCatalog disables duplicate IDs, unknown source types, unsupported versions, and disallowed commands', function (): void {
    $catalog = SkillCatalog::fromManifests([
        [
            'id' => 'valid_skill',
            'version' => 1,
            'title' => ['ru' => 'Валидный'],
            'source_types' => ['document'],
            'allowed_selectors' => ['text_block'],
            'required_commands' => ['text.replace_exact@1'],
            'mode' => 'draft',
        ],
        [
            'id' => 'valid_skill',
            'version' => 1,
            'title' => ['ru' => 'Дубликат'],
            'source_types' => ['document'],
            'allowed_selectors' => ['text_block'],
            'required_commands' => [],
            'mode' => 'read_only',
        ],
        [
            'id' => 'bad_type',
            'version' => 1,
            'title' => ['ru' => 'Неизвестный тип'],
            'source_types' => ['pdf_binary'],
            'allowed_selectors' => ['text_block'],
            'required_commands' => [],
            'mode' => 'read_only',
        ],
        [
            'id' => 'bad_version',
            'version' => 2,
            'title' => ['ru' => 'Старая версия'],
            'source_types' => ['document'],
            'allowed_selectors' => ['text_block'],
            'required_commands' => [],
            'mode' => 'read_only',
        ],
        [
            'id' => 'revoked_cmd',
            'version' => 1,
            'title' => ['ru' => 'Отозванная команда'],
            'source_types' => ['document'],
            'allowed_selectors' => ['text_block'],
            'required_commands' => ['text.revoked@1'],
            'mode' => 'draft',
        ],
    ], allowedCommands: ['text.replace_exact@1']);

    expect(array_column($catalog->all(), 'id'))->toBe(['valid_skill']);
    $reasons = array_column($catalog->disabled(), 'reason', 'id');
    expect($reasons)->toBe([
        'valid_skill' => 'duplicate_id',
        'bad_type' => 'unknown_source_type',
        'bad_version' => 'unsupported_version',
        'revoked_cmd' => 'disallowed_command',
    ]);
});

test('DescribeOfficeTools rejects local paths and arbitrary URLs as source', function (): void {
    expect(DescribeOfficeTools::isDisallowedSource('/etc/passwd'))->toBeTrue()
        ->and(DescribeOfficeTools::isDisallowedSource('./local.json'))->toBeTrue()
        ->and(DescribeOfficeTools::isDisallowedSource('../secret.txt'))->toBeTrue()
        ->and(DescribeOfficeTools::isDisallowedSource('https://example.com/file'))->toBeTrue()
        ->and(DescribeOfficeTools::isDisallowedSource('document'))->toBeFalse()
        ->and(DescribeOfficeTools::isDisallowedSource('spreadsheet'))->toBeFalse();
});

<?php

declare(strict_types=1);

use Orchestra\Testbench\TestCase;

uses(TestCase::class);

test('the performance index migration uses the configured AI connection for its transaction', function (): void {
    $this->app['config']->set('database.connections.ai_indexes', ['driver' => 'sqlite', 'database' => ':memory:']);
    $this->app['config']->set('vaulter-ai.database.connection', 'ai_indexes');

    $migration = require __DIR__.'/../database/migrations/0001_01_01_000704_add_office_performance_indexes.php';

    expect($migration->getConnection())->toBe('ai_indexes');

    $this->app['config']->set('vaulter-ai.database.connection', 'ai_indexes::write');
    $migration = require __DIR__.'/../database/migrations/0001_01_01_000704_add_office_performance_indexes.php';

    expect($migration->getConnection())->toBe('ai_indexes::write');
});

test('migration prefixes are unique across packages except for released pairs', function (): void {
    $packages = dirname(__DIR__, 2);
    $files = glob($packages.'/*/database/migrations/*.php');
    expect($files)->not->toBeEmpty();

    $byPrefix = [];
    foreach ($files as $file) {
        expect(preg_match('/^(\d{4}_\d{2}_\d{2}_\d{6})_/', basename($file), $matches))->toBe(1, $file);
        $byPrefix[$matches[1]][] = substr($file, strlen($packages) + 1);
    }

    // Laravel records migration names, so keep these released filenames intact.
    $releasedPairs = [
        '0001_01_01_000707' => [
            'core/database/migrations/0001_01_01_000707_add_tenant_to_ai_dispatches.php',
            'core/database/migrations/0001_01_01_000707_allow_sheet_range_read_tokens.php',
        ],
        '0001_01_01_000710' => [
            'core/database/migrations/0001_01_01_000710_add_run_completion_contract.php',
            'documents/database/migrations/0001_01_01_000710_create_ai_review_projections.php',
        ],
        '0001_01_01_000715' => [
            'core/database/migrations/0001_01_01_000715_allow_opaque_chat_resource_ids.php',
            'documents/database/migrations/0001_01_01_000715_add_projection_head_provenance.php',
        ],
    ];

    foreach ($byPrefix as $prefix => $paths) {
        if (count($paths) > 1) {
            expect($paths)->toBe($releasedPairs[$prefix] ?? []);
        }
    }
});

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Tests\Feature;

use Vaulter\Ai\Core\OfficeServiceProvider;
use Vaulter\Ai\Documents\DocumentsAiServiceProvider;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

final class AutoLoadMigrationsGateTest extends OfficeTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('packman.schema.auto_load_migrations', false);
    }

    protected function defineDatabaseMigrations(): void {}

    public function test_managed_host_can_discover_both_unregistered_migration_directories(): void
    {
        $paths = array_map(realpath(...), $this->app->make('migrator')->paths());
        foreach ([OfficeServiceProvider::class, DocumentsAiServiceProvider::class] as $provider) {
            $directory = realpath($provider::migrationPath());
            self::assertIsString($directory);
            self::assertNotEmpty(glob($directory.'/*.php'));
            self::assertNotContains($directory, $paths);
        }
    }
}

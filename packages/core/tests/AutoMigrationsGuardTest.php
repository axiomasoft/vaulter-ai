<?php

declare(strict_types=1);

use Illuminate\Auth\AuthServiceProvider;
use Illuminate\Bus\BusServiceProvider;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\MigrationServiceProvider;
use Illuminate\Encryption\EncryptionServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Routing\Router;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;
use Vaulter\Ai\Core\OfficeServiceProvider;
use Vaulter\Ai\Documents\DocumentsAiServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;

function bootIsolatedAiApp(bool|string|null $autoLoadMigrations = null, ?bool $autoLoadRoutes = null): Application
{
    $basePath = sys_get_temp_dir().'/vaulter-ai-s21-'.bin2hex(random_bytes(4));
    @mkdir($basePath, 0775, true);

    $app = new Application($basePath);
    $app->singleton(HttpKernelContract::class, HttpKernel::class);
    $app->singleton(ConsoleKernelContract::class, ConsoleKernel::class);
    $app->singleton(ExceptionHandler::class, Handler::class);
    $app->instance('env', 'testing');
    $config = new ConfigRepository([
        'app' => [
            'name' => 'VaulterAiS21Test',
            'env' => 'testing',
            'key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'cipher' => 'AES-256-CBC',
        ],
        'database' => [
            'default' => 'sqlite',
            'migrations' => ['table' => 'migrations', 'update_date_on_publish' => true],
            'connections' => [
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            ],
        ],
        'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']]],
        'filesystems' => ['default' => 'local', 'disks' => ['local' => ['driver' => 'local', 'root' => $basePath.'/storage']]],
    ]);
    if ($autoLoadMigrations !== null) {
        $config->set('packman.schema.auto_load_migrations', $autoLoadMigrations);
    }
    if ($autoLoadRoutes !== null) {
        $config->set('vaulter-ai.database.auto_load_routes', $autoLoadRoutes);
    }
    $app->instance('config', $config);

    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);

    foreach ([
        EventServiceProvider::class,
        FilesystemServiceProvider::class,
        DatabaseServiceProvider::class,
        MigrationServiceProvider::class,
        CacheServiceProvider::class,
        EncryptionServiceProvider::class,
        AuthServiceProvider::class,
        BusServiceProvider::class,
        QueueServiceProvider::class,
        RoutingServiceProvider::class,
        TranslationServiceProvider::class,
        ValidationServiceProvider::class,
        VaulterServiceProvider::class,
        VaulterMediaServiceProvider::class,
        VaulterDriveServiceProvider::class,
        VaulterDocumentsServiceProvider::class,
        OfficeServiceProvider::class,
        DocumentsAiServiceProvider::class,
    ] as $provider) {
        $app->register($provider);
    }

    $app->boot();

    return $app;
}

test('S21 guards suppress migration paths and routes when disabled while keeping defaults backwards-compatible', function (bool|string $autoLoadMigrations): void {
    $previousApp = Facade::getFacadeApplication();
    $previousContainer = Container::getInstance();
    $coreMigDir = realpath(dirname(__DIR__, 1).'/database/migrations');
    $docsMigDir = realpath(dirname(__DIR__, 2).'/documents/database/migrations');

    try {
        $disabledApp = bootIsolatedAiApp(autoLoadMigrations: $autoLoadMigrations, autoLoadRoutes: false);
        $disabledPaths = array_values(array_filter(array_map('realpath', $disabledApp->make('migrator')->paths())));
        /** @var Router $disabledRouter */
        $disabledRouter = $disabledApp->make('router');
        $disabledRouter->getRoutes()->refreshNameLookups();

        expect($disabledPaths)->not->toContain($coreMigDir)
            ->and($disabledPaths)->not->toContain($docsMigDir)
            ->and($disabledRouter->getRoutes()->getByName('vaulter-ai.operations'))->toBeNull()
            ->and($disabledRouter->getRoutes()->getByName('vaulter-ai.workspace.chat.events'))->toBeNull();

        $defaultApp = bootIsolatedAiApp();
        $defaultPaths = array_values(array_filter(array_map('realpath', $defaultApp->make('migrator')->paths())));
        /** @var Router $defaultRouter */
        $defaultRouter = $defaultApp->make('router');
        $defaultRouter->getRoutes()->refreshNameLookups();

        expect($defaultPaths)->toContain($coreMigDir)
            ->and($defaultPaths)->toContain($docsMigDir)
            ->and($defaultRouter->getRoutes()->getByName('vaulter-ai.operations'))->not->toBeNull()
            ->and($defaultRouter->getRoutes()->getByName('vaulter-ai.workspace.chat.events'))->not->toBeNull();
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($previousApp);
        Container::setInstance($previousContainer);
    }
})->with([
    'boolean false' => [false],
    'string false' => ['false'],
]);

test('host SPI bindings for HostPolicy, ProposalSuggestionPort, WakeupTransport and transient TransactionRunner preserve their lifetimes across provider registration', function (): void {
    $previousApp = Facade::getFacadeApplication();
    $previousContainer = Container::getInstance();

    try {
        $app = bootIsolatedAiApp(autoLoadMigrations: false, autoLoadRoutes: false);
        expect($app->bound(\Vaulter\Ai\Core\Contracts\HostPolicy::class))->toBeTrue()
            ->and($app->bound(\Vaulter\Ai\Core\Contracts\ProposalSuggestionPort::class))->toBeTrue()
            ->and($app->bound(\Vaulter\Ai\Core\Contracts\WakeupTransport::class))->toBeTrue()
            ->and($app->make(\Vaulter\Ai\Core\Contracts\TransactionRunner::class))
            ->toBeInstanceOf(\Vaulter\Ai\Documents\Persistence\VaulterTransactionRunner::class);

        // An unresolved transient host TransactionRunner bound before OfficeServiceProvider & DocumentsAiServiceProvider must stay transient.
        $transientApp = new Application(sys_get_temp_dir().'/vaulter-ai-tx-'.bin2hex(random_bytes(4)));
        $transientApp->instance('config', new ConfigRepository([]));
        $transientApp->bind(\Vaulter\Ai\Core\Contracts\TransactionRunner::class, static fn (): \Vaulter\Ai\Core\Contracts\TransactionRunner => new class implements \Vaulter\Ai\Core\Contracts\TransactionRunner
        {
            public function run(\Illuminate\Database\Connection $connection, Closure $callback, ?string $tenantId = null, int $attempts = 3): mixed
            {
                return $callback($connection);
            }

            public function afterCommit(\Illuminate\Database\Connection $connection, Closure $callback): void
            {
                $callback();
            }
        });
        $transientApp->register(OfficeServiceProvider::class);
        $transientApp->register(DocumentsAiServiceProvider::class);

        expect($transientApp->isShared(\Vaulter\Ai\Core\Contracts\TransactionRunner::class))->toBeFalse()
            ->and($transientApp->make(\Vaulter\Ai\Core\Contracts\TransactionRunner::class))
            ->not->toBe($transientApp->make(\Vaulter\Ai\Core\Contracts\TransactionRunner::class));
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($previousApp);
        Container::setInstance($previousContainer);
    }
});

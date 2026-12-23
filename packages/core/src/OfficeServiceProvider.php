<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Actions\ResolveProposal;
use Vaulter\Ai\Core\Console\CheckPublications;
use Vaulter\Ai\Core\Console\DescribeOfficeTools;
use Vaulter\Ai\Core\Console\PruneOfficeData;
use Vaulter\Ai\Core\Console\RecoverOfficeRuns;
use Vaulter\Ai\Core\Console\RotateProviderSecrets;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy;
use Vaulter\Ai\Core\Contracts\ProviderSecretStore;
use Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Contracts\WakeupTransport;
use Vaulter\Ai\Core\Http\NullCallContextResolver;
use Vaulter\Ai\Core\Operations\Describe;
use Vaulter\Ai\Core\Operations\DispatchOfficeOperation;
use Vaulter\Ai\Core\Operations\Read;
use Vaulter\Ai\Core\Operations\RunStateReducer;
use Vaulter\Ai\Core\Operations\Search;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\AllowAllPublicationVisibilityPolicy;
use Vaulter\Ai\Core\Persistence\CompositeSearchCitationProvider;
use Vaulter\Ai\Core\Persistence\ConfigHostPolicy;
use Vaulter\Ai\Core\Persistence\ConfigProviderSecretStore;
use Vaulter\Ai\Core\Persistence\DatabaseProviderSecretStore;
use Vaulter\Ai\Core\Persistence\DefaultProposalApprovalPolicy;
use Vaulter\Ai\Core\Persistence\DefaultTransactionRunner;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\PublicationProfiles;
use Vaulter\Ai\Core\Persistence\ReadTokens;
use Vaulter\Ai\Core\Persistence\RegistryCommandWriteCapability;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Persistence\RunControls;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Persistence\SearchPages;
use Vaulter\Ai\Core\Persistence\SystemClock;
use Vaulter\Ai\Core\Persistence\ToolCallLedger;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Registry\SkillCatalog;
use Vaulter\Ai\Core\Schema\OfficeCoreSchema;
use Vaulter\Ai\Core\Workspace\ChannelChatBridge;
use Vaulter\Ai\Core\Workspace\ChatEventWakeup;
use Vaulter\Ai\Core\Workspace\ChatTools;
use Vaulter\Ai\Core\Workspace\ChatTurn;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Core\Workspace\ProposalDiffBuilder;
use Vaulter\Ai\Core\Workspace\Wakeup\BroadcastWakeupTransport;
use Vaulter\Ai\Core\Workspace\Wakeup\CursorPollWakeupTransport;
use Vaulter\Ai\Core\Workspace\Wakeup\PostgresNotifyWakeupTransport;
use Vaulter\Ai\Core\Workspace\Wakeup\RedisStreamsWakeupTransport;

/**
 * Service provider for axiomasoft/vaulter-ai-core.
 * Registers Office services for the current request or queue job.
 */
final class OfficeServiceProvider extends ServiceProvider
{
    /** Directory for hosts that manage package migrations explicitly. */
    public static function migrationPath(): string
    {
        return __DIR__.'/../database/migrations';
    }

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vaulter-ai.php', 'vaulter-ai');

        $this->app->scopedIf(Clock::class, SystemClock::class);
        $this->app->scoped(WireValidator::class);
        $this->app->scoped(WireErrorMapper::class);
        $this->app->scoped(OfficeRegistry::class);
        $this->app->scoped(SkillCatalog::class);

        $hadHostTransactionRunner = $this->app->bound(TransactionRunner::class);
        $this->app->scopedIf(DefaultTransactionRunner::class);
        $this->app->scopedIf(TransactionRunner::class, DefaultTransactionRunner::class);

        $this->app->scoped(OfficeDatabase::class, static fn (Container $app): OfficeDatabase => new OfficeDatabase(
            $app->make(DatabaseManager::class),
            $app->make(ConfigRepository::class),
            $app->make(TransactionRunner::class),
        ));

        $this->app->scoped(PayloadCipher::class, static fn (Container $app): PayloadCipher => new PayloadCipher(
            $app->make(ConfigRepository::class),
        ));

        $this->app->scoped(OfficeCoreSchema::class);
        $this->app->scoped(SearchPages::class);
        $this->app->scoped(ReadTokens::class);
        $this->app->scoped(Proposals::class);
        $this->app->scoped(OwnerRoutes::class);
        $this->app->scoped(RunControls::class);
        $this->app->scoped(Runs::class);
        $this->app->scoped(RunAuthority::class);

        $this->app->scopedIf(HostPolicy::class, ConfigHostPolicy::class);
        $this->app->scopedIf(ProposalApprovalPolicy::class, DefaultProposalApprovalPolicy::class);
        $this->app->scoped(PublicationProfiles::class);
        $this->app->scopedIf(PublicationVisibilityPolicy::class, AllowAllPublicationVisibilityPolicy::class);
        $this->app->scopedIf(SearchCitationProvider::class, static function (Container $app): SearchCitationProvider {
            $providers = [];
            foreach ($app->tagged('office.search_citation_provider') as $provider) {
                if ($provider instanceof SearchCitationProvider) {
                    $providers[] = $provider;
                }
            }

            return new CompositeSearchCitationProvider($providers);
        });
        $this->app->scopedIf(ConfigProviderSecretStore::class);
        $this->app->scopedIf(DatabaseProviderSecretStore::class);
        $this->app->scopedIf(ProviderSecretStore::class, DatabaseProviderSecretStore::class);
        $hadHostCommandWriteCapability = $this->app->bound(CommandWriteCapability::class);
        $this->app->scopedIf(RegistryCommandWriteCapability::class);
        $this->app->scopedIf(CommandWriteCapability::class, RegistryCommandWriteCapability::class);
        $this->app->scopedIf(CallContextResolver::class, NullCallContextResolver::class);

        $vendorDefaults = $this->app->bound('vaulter-ai.core.vendor_default_closures')
            ? $this->app->make('vaulter-ai.core.vendor_default_closures')
            : [];
        $vendorDefaults = is_array($vendorDefaults) ? $vendorDefaults : [];
        $readConcrete = Closure::bind(
            fn (string $abstract): mixed => $this->bindings[$abstract]['concrete'] ?? null,
            $this->app,
            LaravelContainer::class,
        );

        if ($readConcrete instanceof Closure) {
            if (! $hadHostTransactionRunner && ($concrete = $readConcrete(TransactionRunner::class)) !== null) {
                $vendorDefaults[TransactionRunner::class] = $concrete;
            }

            if (! $hadHostCommandWriteCapability && ($concrete = $readConcrete(CommandWriteCapability::class)) !== null) {
                $vendorDefaults[CommandWriteCapability::class] = $concrete;
            }
        }

        $this->app->instance('vaulter-ai.core.vendor_default_closures', $vendorDefaults);

        $this->app->scoped(Search::class);
        $this->app->scoped(Read::class);
        $this->app->scoped(Describe::class);
        $this->app->scopedIf(Office::class, DispatchOfficeOperation::class);
        $this->app->scoped(RunStateReducer::class);
        $this->app->scoped(StepCommitCoordinator::class);
        $this->app->scoped(ProposalDiffBuilder::class);
        $this->app->scoped(ResolveProposal::class);
        $this->app->scoped(OfficeWorkspaceService::class);
        $this->app->scoped(ToolCallLedger::class);
        $this->app->scopedIf(WakeupTransport::class, static fn (Container $app): WakeupTransport => self::resolveWakeupTransport(
            $app->make(OfficeDatabase::class),
            $app->make(ConfigRepository::class),
            $app->make(HttpFactory::class),
            $app,
        ));
        $this->app->scopedIf(ChatEventWakeup::class, static fn (Container $app): ChatEventWakeup => self::chatWakeup(
            $app->make(WakeupTransport::class),
        ));
        $this->app->scoped(ChatWorkspace::class);
        $this->app->scoped(ChatTools::class);
        $this->app->scoped(ChatTurn::class);
        $this->app->scoped(ChannelChatBridge::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/vaulter-ai.php' => $this->app->configPath('vaulter-ai.php'),
        ], 'vaulter-ai-config');

        $config = $this->app->make(ConfigRepository::class);
        if ($config->get('packman.schema.auto_load_migrations', true) === true) {
            $this->loadMigrationsFrom(self::migrationPath());
        }
        if ((bool) $config->get('vaulter-ai.database.auto_load_routes', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
            $this->loadRoutesFrom(__DIR__.'/../routes/workspace.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([CheckPublications::class, DescribeOfficeTools::class, RotateProviderSecrets::class, RecoverOfficeRuns::class, PruneOfficeData::class]);
        }

        $this->app->booted(function (): void {
            $this->callAfterResolving(OfficeRegistry::class, static fn (OfficeRegistry $registry) => $registry->freeze());
        });
    }

    private static function resolveWakeupTransport(
        OfficeDatabase $db,
        ConfigRepository $config,
        HttpFactory $http,
        Container $container,
    ): WakeupTransport {
        $driver = $config->get('vaulter-ai.chat.wakeup_transport');
        $normalized = is_string($driver) ? strtolower(trim($driver)) : '';

        return match ($normalized) {
            'redis_streams', 'redis' => new RedisStreamsWakeupTransport($db, $config, $container),
            'broadcast', 'reverb' => new BroadcastWakeupTransport($db, $container),
            'cursor_poll', 'poll' => new CursorPollWakeupTransport,
            default => new PostgresNotifyWakeupTransport($db, $config, $http),
        };
    }

    private static function chatWakeup(WakeupTransport $transport): ChatEventWakeup
    {
        return new class($transport) implements ChatEventWakeup
        {
            public function __construct(
                private readonly WakeupTransport $transport,
            ) {}

            public function notify(string $sessionId): void
            {
                $this->transport->publish($sessionId);
            }

            /** @return Closure(int): bool */
            public function subscribe(string $sessionId): Closure
            {
                return $this->transport->subscribe($sessionId);
            }
        };
    }
}

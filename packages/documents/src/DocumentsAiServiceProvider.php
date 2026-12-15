<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents;

use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\ProposalCommitGuard;
use Vaulter\Ai\Core\Contracts\ProposalSuggestionPort;
use Vaulter\Ai\Core\Contracts\ProposalTargetCompatibility;
use Vaulter\Ai\Core\Contracts\ProposalTargetVisibility;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Persistence\DefaultTransactionRunner;
use Vaulter\Ai\Core\Persistence\RegistryCommandWriteCapability;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Documents\Commands\DeleteBlock;
use Vaulter\Ai\Documents\Commands\InsertBlock;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Console\RebuildTextIndex;
use Vaulter\Ai\Documents\Console\ReconcileOfficeReview;
use Vaulter\Ai\Documents\Contracts\DocumentScopeResolver;
use Vaulter\Ai\Documents\Host\DocumentsCommandWriteCapability;
use Vaulter\Ai\Documents\Host\PublishedText;
use Vaulter\Ai\Documents\Host\TextDocumentAccess;
use Vaulter\Ai\Documents\Host\VaulterResourceDirectory;
use Vaulter\Ai\Documents\Persistence\TextCommands;
use Vaulter\Ai\Documents\Persistence\VaulterTransactionRunner;
use Vaulter\Ai\Documents\Projection\DefaultDocumentScopeResolver;
use Vaulter\Ai\Documents\Projection\IndexText;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Ai\Documents\Projection\TextProjectionOutboxConsumer;
use Vaulter\Ai\Documents\Projection\TextProjectionReader;
use Vaulter\Ai\Documents\Read\TextReader;
use Vaulter\Ai\Documents\Schema\AiDocumentsSchema;
use Vaulter\Ai\Documents\Suggestions\OfficeReviewNotifications;
use Vaulter\Ai\Documents\Suggestions\ProposalSuggestionBridge;
use Vaulter\Ai\Documents\Writing\DocumentCommentOwner;
use Vaulter\Ai\Documents\Writing\SingleTextOwner;
use Vaulter\Ai\Documents\Writing\TextProposalCompatibility;
use Vaulter\Ai\Documents\Writing\TextProposalVisibility;
use Vaulter\Documents\Events\Documents\DocumentContentUpdated;
use Vaulter\Documents\Events\Documents\DocumentCreated;
use Vaulter\Documents\Events\Revisions\DocumentRestored;
use Vaulter\Documents\Events\Revisions\DocumentRevisionCreated;
use Vaulter\Drive\Events\Nodes\NodeRestored;
use Vaulter\Laravel\VaulterPluginRegistrar;

/**
 * Service provider for axiomasoft/vaulter-ai-documents.
 * Registers AI Documents migrations, projector listeners, TextReader, and ReplaceExact descriptor.
 */
final class DocumentsAiServiceProvider extends ServiceProvider
{
    /** Directory for hosts that manage package migrations explicitly. */
    public static function migrationPath(): string
    {
        return __DIR__.'/../database/migrations';
    }

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vaulter-ai-documents.php', 'vaulter-ai-documents');

        $this->app->scoped(RichTextBlockExtractor::class);
        $this->app->scoped(DefaultDocumentScopeResolver::class);
        $this->app->scoped(ProposalSuggestionBridge::class);
        $this->app->scoped(OfficeReviewNotifications::class);
        $this->app->scopedIf(ProposalCommitGuard::class, OfficeReviewNotifications::class);
        $this->app->scopedIf(ProposalSuggestionPort::class, static function (Container $app): ProposalSuggestionPort {
            $config = $app->make(Repository::class);
            if ($config->get('vaulter-ai-documents.review_mirror.legacy') === true
                && $config->get('vaulter-ai-documents.review_mirror.enabled') !== true) {
                return $app->make(ProposalSuggestionBridge::class);
            }

            return $app->make(OfficeReviewNotifications::class);
        });
        $this->app->scopedIf(ProposalTargetCompatibility::class, TextProposalCompatibility::class);
        $this->app->scopedIf(ProposalTargetVisibility::class, TextProposalVisibility::class);
        $this->app->scopedIf(DocumentScopeResolver::class, DefaultDocumentScopeResolver::class);

        $this->app->scoped(AiDocumentsSchema::class);
        $this->app->scoped(VaulterTransactionRunner::class);
        $this->registerDefaultOrHostAwareBinding(
            TransactionRunner::class,
            DefaultTransactionRunner::class,
            VaulterTransactionRunner::class,
        );
        $this->app->scoped(TextCommands::class);
        $this->app->scoped(IndexText::class);
        $this->app->scoped(TextProjectionOutboxConsumer::class);
        $this->app->scoped(TextProjectionReader::class);
        $this->app->scoped(PublishedText::class);
        $this->app->scoped(TextReader::class);
        $this->app->scoped(AddComment::class);
        $this->app->scoped(DocumentCommentOwner::class);
        $this->app->scoped(ReplaceExact::class);
        $this->app->scoped(InsertBlock::class);
        $this->app->scoped(DeleteBlock::class);

        $this->app->scopedIf(ResourceDirectory::class, VaulterResourceDirectory::class);
        $this->app->scoped(DocumentsCommandWriteCapability::class, static fn (Container $app): DocumentsCommandWriteCapability => new DocumentsCommandWriteCapability(
            registry: $app->make(OfficeRegistry::class),
            access: $app->make(TextDocumentAccess::class),
            fallback: $app->make(RegistryCommandWriteCapability::class),
            directory: $app->make(ResourceDirectory::class),
        ));
        $this->registerDefaultOrHostAwareBinding(
            CommandWriteCapability::class,
            RegistryCommandWriteCapability::class,
            DocumentsCommandWriteCapability::class,
        );

        if (class_exists(VaulterPluginRegistrar::class)) {
            VaulterPluginRegistrar::register($this->app, AiDocumentsModule::class, dirname(__DIR__).'/composer.json');
        }
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/vaulter-ai-documents.php' => $this->app->configPath('vaulter-ai-documents.php'),
        ], 'vaulter-ai-documents-config');

        if ($this->app->make(Repository::class)->get('packman.schema.auto_load_migrations', true) === true) {
            $this->loadMigrationsFrom(self::migrationPath());
        }

        if ($this->app->runningInConsole()) {
            $this->commands([RebuildTextIndex::class, ReconcileOfficeReview::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule, Container $app): void {
                if ($app->make(Repository::class)->get('vaulter-ai-documents.review_mirror.enabled') === true) {
                    $schedule->command('vaulter-ai:review-reconcile')->everyMinute();
                }
            });
        }

        $this->app->make(AiDocumentsSchema::class)->assertSameConnectionAsCore();

        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $singleTextOwner = $app->make(SingleTextOwner::class);
            $commentOwner = $app->make(DocumentCommentOwner::class);
            $registry->registerReader($app->make(TextReader::class));
            $registry->registerCommand($app->make(ReplaceExact::class));
            $registry->registerCommand($app->make(InsertBlock::class));
            $registry->registerCommand($app->make(DeleteBlock::class));
            $registry->registerCommand($app->make(AddComment::class));
            $registry->registerOwner(ReplaceExact::COMMAND, 'snapshot', $singleTextOwner);
            $registry->registerOwner(InsertBlock::COMMAND, 'snapshot', $singleTextOwner);
            $registry->registerOwner(DeleteBlock::COMMAND, 'snapshot', $singleTextOwner);
            $registry->registerOwner(AddComment::COMMAND, 'snapshot', $commentOwner);
            $registry->registerOwner(AddComment::COMMAND, 'journal', $commentOwner);
        });

        $this->registerProjectionListeners();
    }

    private function registerProjectionListeners(): void
    {
        $events = $this->app->make(Dispatcher::class);
        foreach ([DocumentCreated::class, DocumentContentUpdated::class, DocumentRestored::class, DocumentRevisionCreated::class, NodeRestored::class] as $event) {
            $events->listen($event, IndexText::class);
        }
    }

    /**
     * @param  class-string  $contract
     * @param  class-string  $coreDefault
     * @param  class-string  $documentsDefault
     */
    private function registerDefaultOrHostAwareBinding(string $contract, string $coreDefault, string $documentsDefault): void
    {
        if (! $this->app->bound($contract)) {
            $this->app->scoped($contract, $documentsDefault);

            return;
        }

        $hasInstance = Closure::bind(
            fn (string $abstract): bool => array_key_exists($abstract, $this->instances),
            $this->app,
            LaravelContainer::class,
        );
        $readInstance = Closure::bind(
            fn (string $abstract): mixed => $this->instances[$abstract] ?? null,
            $this->app,
            LaravelContainer::class,
        );

        if ($hasInstance instanceof Closure && $readInstance instanceof Closure && $hasInstance($contract)) {
            if ($readInstance($contract) instanceof $coreDefault) {
                $this->app->scoped($contract, $documentsDefault);
            }

            return;
        }

        $vendorDefaults = $this->app->bound('vaulter-ai.core.vendor_default_closures')
            ? $this->app->make('vaulter-ai.core.vendor_default_closures')
            : null;
        $readConcrete = Closure::bind(
            fn (string $abstract): mixed => $this->bindings[$abstract]['concrete'] ?? null,
            $this->app,
            LaravelContainer::class,
        );
        $currentConcrete = $readConcrete instanceof Closure ? $readConcrete($contract) : null;

        if (is_array($vendorDefaults) && ($vendorDefaults[$contract] ?? null) instanceof Closure && $currentConcrete === $vendorDefaults[$contract]) {
            $this->app->scoped($contract, $documentsDefault);
        }
    }
}

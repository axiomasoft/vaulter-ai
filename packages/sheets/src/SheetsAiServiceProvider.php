<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\EstimateSource;
use Vaulter\Ai\Core\Contracts\ProposalTargetCompatibility;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Sheets\Commands\FillFormula;
use Vaulter\Ai\Sheets\Commands\FillFormulaAddition;
use Vaulter\Ai\Sheets\Host\SheetCommandWriteCapability;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\SheetResourceDirectory;
use Vaulter\Ai\Sheets\Persistence\SheetsTransactionRunner;
use Vaulter\Ai\Sheets\Read\EstimateComparison;
use Vaulter\Ai\Sheets\Read\SheetReader;
use Vaulter\Ai\Sheets\Search\SheetSearchMetadataProvider;
use Vaulter\Ai\Sheets\Writing\FormulaCompatibility;
use Vaulter\Ai\Sheets\Writing\SheetCommandOwner;
use Vaulter\Laravel\VaulterPluginRegistrar;
use Vaulter\Sheets\Contracts\WorkbookSemanticReferenceReader;

/**
 * Service provider for axiomasoft/vaulter-ai-sheets.
 * Registers the sheet reader and snapshot formula commands.
 */
final class SheetsAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vaulter-ai-sheets.php', 'vaulter-ai-sheets');

        $this->app->scoped(SheetDocumentAccess::class);
        $this->app->scoped(SheetResourceDirectory::class);
        $this->app->bindIf('vaulter-ai.default.sheet_directory', static fn (Container $app): SheetResourceDirectory => $app->make(SheetResourceDirectory::class));
        $this->app->tag(['vaulter-ai.default.sheet_directory'], 'office.resource_directory');
        $this->app->scoped(SheetsTransactionRunner::class);
        $this->app->scoped(SheetReader::class);
        if (interface_exists(WorkbookSemanticReferenceReader::class)) {
            $this->app->scopedIf(EstimateSource::class, EstimateComparison::class);
        }
        $this->app->scoped(SheetSearchMetadataProvider::class);
        $this->app->tag([SheetSearchMetadataProvider::class], 'office.search_citation_provider');
        $this->app->scoped(FillFormula::class);
        $this->app->scoped(FillFormulaAddition::class);
        $this->app->scoped(SheetCommandOwner::class);

        $this->app->extend(CommandWriteCapability::class, static fn (CommandWriteCapability $fallback, Container $app): CommandWriteCapability => new SheetCommandWriteCapability(
            $fallback,
            $app->make(SheetDocumentAccess::class),
            $app->make(OfficeRegistry::class),
        ));

        // Yield to vaulter-ai-documents's authoritative VaulterTransactionRunner via the default slot.
        $this->app->bindIf('vaulter-ai.default.transaction_runner', static fn (Container $app): TransactionRunner => $app->make(SheetsTransactionRunner::class));
        $this->app->scopedIf(TransactionRunner::class, static fn (Container $app): TransactionRunner => $app->make(SheetsTransactionRunner::class));

        if (class_exists(VaulterPluginRegistrar::class)) {
            VaulterPluginRegistrar::register($this->app, AiSheetsModule::class, dirname(__DIR__).'/composer.json');
        }
    }

    public function boot(): void
    {
        // Wait until every provider has registered its text or host-specific policy.
        if ($this->app->bound(ProposalTargetCompatibility::class)) {
            $this->app->extend(ProposalTargetCompatibility::class, static fn (ProposalTargetCompatibility $other, Container $app): FormulaCompatibility => new FormulaCompatibility($app->make(SheetDocumentAccess::class), $other));
        } else {
            $this->app->scoped(ProposalTargetCompatibility::class, static fn (Container $app): FormulaCompatibility => new FormulaCompatibility($app->make(SheetDocumentAccess::class)));
        }

        $this->publishes([
            __DIR__.'/../config/vaulter-ai-sheets.php' => $this->app->configPath('vaulter-ai-sheets.php'),
        ], 'vaulter-ai-sheets-config');

        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerReader($app->make(SheetReader::class));
            $registry->registerCommand($app->make(FillFormula::class));
            $registry->registerCommand($app->make(FillFormulaAddition::class));
            $owner = $app->make(SheetCommandOwner::class);
            $registry->registerOwner(FillFormula::COMMAND, 'snapshot', $owner);
            $registry->registerOwner(FillFormulaAddition::COMMAND, 'snapshot', $owner);
        });
    }
}

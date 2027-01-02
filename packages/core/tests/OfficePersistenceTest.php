<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Ai\Core\Contracts\PrunesOfficeData;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Persistence\DefaultTransactionRunner;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\PruneBatch;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

abstract class StandaloneOfficePersistenceTestCase extends OfficeTestCase
{
    protected bool $bootVaulterDomain = false;
}

uses(StandaloneOfficePersistenceTestCase::class);

test('standalone Office runs transactions and prunes without owner packages', function (): void {
    $spi = (new ReflectionClass(TransactionRunner::class))->getAttributes(Spi::class);
    expect($spi)->toHaveCount(1)
        ->and($spi[0]->newInstance()->kind)->toBe(SpiKind::Implement)
        ->and(app(TransactionRunner::class))->toBeInstanceOf(DefaultTransactionRunner::class)
        ->and(app()->tagged(PrunesOfficeData::TAG))->toBe([]);
    $db = app(OfficeDatabase::class);
    expect($db->transaction(fn () => $db->connection()->transactionLevel()))->toBe(1);

    $this->artisan('office:prune-data')->expectsOutput('Pruned 0 expired records.')->assertSuccessful();
});

test('tagged pruners share the Office transaction and contribute to preview and deletion counts', function (): void {
    $pruner = new class implements PrunesOfficeData
    {
        public function protectedProposalIds(): ?Builder
        {
            expect(app(OfficeDatabase::class)->connection()->transactionLevel())->toBe(1);

            return null;
        }

        public function prune(PruneBatch $batch, Builder $remainingProposals): int
        {
            expect(app(OfficeDatabase::class)->connection()->transactionLevel())->toBe(1)
                ->and($remainingProposals->exists())->toBeFalse()
                ->and($batch->limit)->toBe(7);

            return $batch->dryRun ? 3 : 2;
        }
    };
    $this->app->instance($pruner::class, $pruner);
    $this->app->tag([$pruner::class], PrunesOfficeData::TAG);

    $this->artisan('office:prune-data --limit=7 --dry-run')->expectsOutput('Dry run: would prune 3 expired records.')->assertSuccessful();
    $this->artisan('office:prune-data --limit=7')->expectsOutput('Pruned 2 expired records.')->assertSuccessful();
});

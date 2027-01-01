<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Persistence\DefaultTransactionRunner;
use Vaulter\Ai\Drive\VaulterTransactionRunner;
use Vaulter\Ai\Sheets\Host\SheetResourceDirectory;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Enums\Access\InheritanceRestriction;
use Vaulter\Exceptions\Database\ConcurrentUpdateException;

abstract class StandaloneSheetDirectoryTestCase extends OfficeTestCase
{
    protected bool $bootDocumentsAi = false;
}

uses(StandaloneSheetDirectoryTestCase::class);

test('standalone Sheets enforces Drive visibility, type and edit rights for lookups and batches', function (): void {
    $fixture = new SheetCommandFixture($this->app);
    $directory = app(ResourceDirectory::class);
    expect($directory)->toBe(app(SheetResourceDirectory::class));

    $drive = $fixture->drive;
    $folder = $drive->folders()->create('Private');
    $drive->access()->restrictInheritance($folder->id, InheritanceRestriction::Empty);
    $payload = $fixture->snapshot()->content->toArray();
    $hidden = Documents::in($drive)->create('Hidden', 'vaulter/spreadsheet', $payload, $folder->id);
    $second = Documents::in($drive)->create('Visible', 'vaulter/spreadsheet', $payload);
    $text = Documents::in($drive)->create('Text', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'p1']]],
    ]);
    $context = new CallContext('61', 'default', $fixture->context->effectiveSubject, 'sheets', actor: $fixture->actor);
    $ids = [$second->id, $hidden->id, $text->id, $fixture->node->id];
    $visible = [$second->id, $fixture->node->id];

    expect($directory->findAccessible($context, $hidden->id))->toBeNull()
        ->and($directory->findAccessible($context, $text->id))->toBeNull()
        ->and($directory->findAccessible($context, $second->id, 'edit')?->resourceType)->toBe(ResourceType::Sheet)
        ->and(array_keys($directory->filterAccessible($context, $ids, 'edit')))->toBe($visible);

    $fixture->downgradeToReader();
    $large = [...$ids, $folder->id, $drive->root()->id, (string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    expect(array_keys($directory->filterAccessible($context, $large)))->toBe($visible)
        ->and($directory->filterAccessible($context, $large, 'edit'))->toBe([])
        ->and($directory->findAccessible($context, $second->id, 'edit'))->toBeNull();

    $bound = clone $directory;
    $bound->bindDriveScope($drive->snapshot()->id, '061', 'default');
    expect($bound->findAccessible($fixture->context, $second->id))->toBeNull()
        ->and($bound->filterAccessible($context, $ids))->toBe([])
        ->and($directory->findAccessible($context, $second->id)?->resourceId)->toBe($second->id);
});

test('standalone Sheets uses Vaulter retries and only publishes the successful attempt', function (): void {
    $runner = app(TransactionRunner::class);
    $connection = app(VaulterDatabase::class)->connection();
    expect($runner)->toBeInstanceOf(VaulterTransactionRunner::class);

    $attempts = 0;
    $committed = [];
    $result = $runner->run($connection, static function (Connection $tx) use ($connection, $runner, &$attempts, &$committed): int {
        expect($tx)->toBe($connection)->and($tx->transactionLevel())->toBe(1);
        $attempt = ++$attempts;
        $runner->afterCommit($tx, static function () use ($attempt, &$committed): void {
            $committed[] = $attempt;
        });
        expect($committed)->toBe([]);
        if ($attempt === 1) {
            throw new ConcurrentUpdateException;
        }

        return $attempt;
    }, tenantId: '61', attempts: 2);

    expect($result)->toBe(2)->and($committed)->toBe([2])
        ->and(app()->resolved(DefaultTransactionRunner::class))->toBeFalse();
});

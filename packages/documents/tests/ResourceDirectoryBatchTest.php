<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Projection\DefaultDocumentScopeResolver;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TestOwner;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Enums\Access\InheritanceRestriction;
use Vaulter\Drive\Facades\Vaulter;

uses(OfficeTestCase::class);

test('bigint projection scopes normalize numeric tenant keys and reject invalid keys', function (): void {
    $scopes = new DefaultDocumentScopeResolver(new IdsOptions(hostKeys: 'bigint'), config());
    $scopes->bindDriveScope('drive', '061', 'project');
    $context = new CallContext('61', 'project', 'user/1');

    expect($scopes->forContext($context)['tenant_id'])->toBe(61)
        ->and($scopes->forDriveEvent(null, 'drive'))->toBe($scopes->forContext($context))
        ->and(fn () => $scopes->forDriveEvent('invalid', 'other'))->toThrow(OfficeException::class);
});

test('filterAccessible resolves the caller drives once per batch, not once per resource', function (): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '61');

    $actor = TestActor::query()->create(['name' => 'Batch', 'email' => 'batch@example.test']);
    $ids = [];
    $body = [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'p1'], 'content' => [['type' => 'text', 'text' => 'x']]]],
    ];
    for ($d = 1; $d <= 3; $d++) {
        $drive = Vaulter::drive(TestOwner::query()->create(['name' => "Org {$d}"]))->asSystem('seed');
        $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));
        for ($i = 1; $i <= 2; $i++) {
            $ids[] = Documents::in($drive)->create("Doc {$d}.{$i}", 'vaulter/rich-text', $body)->id;
        }
    }
    $folder = $drive->folders()->create('Private');
    $drive->access()->restrictInheritance($folder->id, InheritanceRestriction::Empty);
    $hidden = Documents::in($drive)->create('Hidden', 'vaulter/rich-text', $body, $folder->id);
    $ids = array_reverse($ids);

    // Count the pages of the caller's drive listing.
    $driveListings = 0;
    $this->app->make(VaulterDatabase::class)->connection()->listen(static function (QueryExecuted $query) use (&$driveListings): void {
        if (str_contains($query->sql, 'from "v_drives"') && str_contains($query->sql, 'order by "id" asc limit')) {
            $driveListings++;
        }
    });

    // No pinned drive: the directory has to discover the caller's drives.
    $ctx = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'documents', '1', null, $actor);
    $directory = $this->app->make(ResourceDirectory::class);
    $small = [$hidden->id, ...$ids, '01900000-0000-7000-8000-000000000000'];
    $large = [...$small, $folder->id];
    expect(array_keys($directory->filterAccessible($ctx, $small)))->toBe($ids)
        ->and($driveListings)->toBe(1)
        ->and(array_keys($directory->filterAccessible($ctx, $large)))->toBe($ids)
        ->and($driveListings)->toBe(2)
        ->and($directory->filterAccessible($ctx, $large, 'edit'))->toBe([])
        ->and($driveListings)->toBe(3)
        ->and($directory->findAccessible($ctx, $ids[0])?->resourceId)->toBe($ids[0])
        ->and($directory->findAccessible($ctx, $hidden->id))->toBeNull();
});

test('DocumentsCommandWriteCapability reads write mode and capability without FOR UPDATE locks', function (): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '61');

    $actor = TestActor::query()->create(['name' => 'CapNoLock', 'email' => 'cap-nolock@example.test']);
    $drive = Vaulter::drive(TestOwner::query()->create(['name' => 'Cap Org']))->asSystem('seed');
    $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::WRITER));
    $doc = Documents::in($drive)->create('No Lock Doc', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'p1'], 'content' => [['type' => 'text', 'text' => 'hello']]]],
    ]);

    $forUpdateCount = 0;
    $this->app->make(VaulterDatabase::class)->connection()->listen(static function (QueryExecuted $query) use (&$forUpdateCount): void {
        if (stripos($query->sql, 'for update') !== false) {
            $forUpdateCount++;
        }
    });

    $ctx = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'documents', '1', $drive->snapshot()->id, $actor);
    $entry = $this->app->make(ResourceDirectory::class)->findAccessible($ctx, $doc->id);
    $descriptor = $this->app->make(OfficeRegistry::class)->command(ReplaceExact::COMMAND)?->descriptor();
    expect($entry)->not->toBeNull()->and($descriptor)->not->toBeNull();

    $cap = $this->app->make(CommandWriteCapability::class);
    expect($cap->canWrite($ctx, $entry, $descriptor))->toBeTrue()
        ->and($forUpdateCount)->toBe(0);
});

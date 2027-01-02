<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Search\SheetSearchMetadataProvider;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Sheets\Contracts\WorkbookCatalogReader;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;

uses(OfficeTestCase::class);

it('batches deduplicated nodes across drives at <=50 total per catalogMany call and never refetches omitted nodes', function (): void {
    $calls = [];
    $reader = new class($calls) implements WorkbookCatalogReader
    {
        /** @param list<array<array-key, list<string>>> $calls */
        public function __construct(public array &$calls) {}

        public function catalogMany(Authorizable $actor, array $nodesByDrive): array
        {
            $this->calls[] = $nodesByDrive;
            $out = [];
            foreach ($nodesByDrive as $ids) {
                foreach ($ids as $id) {
                    if ($id === 'n-1') {
                        $out[$id] = [
                            'marker' => new WorkbookMarker(1, 1, str_repeat('a', 64)),
                            'sheets' => ['s1' => 'Budget'],
                            'tables' => ['t1' => ['sheet_id' => 's1', 'columns' => ['c1' => 'Revenue']]],
                        ];
                    }
                }
            }

            return $out;
        }
    };

    $access = app(SheetDocumentAccess::class);
    $actor = Mockery::mock(Authorizable::class);
    $context = new CallContext('t1', 'p1', 'u1', actor: $actor, driveId: 'd-default');
    $entries = [];
    for ($i = 1; $i <= 55; $i++) {
        $entries[] = new ResourceEntry("n-{$i}", ResourceType::Sheet, "Sheet {$i}", driveId: $i <= 30 ? 'd-1' : 'd-2');
    }
    // Duplicate entry must be deduplicated before batching.
    $entries[] = new ResourceEntry('n-1', ResourceType::Sheet, 'Sheet 1 dup', driveId: 'd-1');

    $provider = new SheetSearchMetadataProvider($access, $reader);
    $citations = $provider->citationsFor($context, 'revenue', $entries);

    expect($calls)->toHaveCount(2);
    $firstTotal = array_sum(array_map('count', $calls[0]));
    $secondTotal = array_sum(array_map('count', $calls[1]));
    expect($firstTotal)->toBe(50)
        ->and($secondTotal)->toBe(5)
        ->and($citations)->toHaveKey('n-1')
        ->and($citations['n-1'][0]['snippet'])->toBe('Budget / Revenue');
});

it('subdivides catalogMany batches on limit_exceeded', function (): void {
    $calls = [];
    $reader = new class($calls) implements WorkbookCatalogReader
    {
        /** @param list<int> $calls */
        public function __construct(public array &$calls) {}

        public function catalogMany(Authorizable $actor, array $nodesByDrive): array
        {
            $count = array_sum(array_map('count', $nodesByDrive));
            $this->calls[] = $count;
            if ($count > 2) {
                throw new WorkbookProblem('limit_exceeded', 413);
            }

            $out = [];
            foreach ($nodesByDrive as $ids) {
                foreach ($ids as $id) {
                    $out[$id] = [
                        'marker' => new WorkbookMarker(1, 1, str_repeat('a', 64)),
                        'sheets' => ['s1' => 'Summary'],
                        'tables' => ['t1' => ['sheet_id' => 's1', 'columns' => ['c1' => 'Total']]],
                    ];
                }
            }

            return $out;
        }
    };

    $access = app(SheetDocumentAccess::class);
    $actor = Mockery::mock(Authorizable::class);
    $context = new CallContext('t1', 'p1', 'u1', actor: $actor, driveId: 'd-1');
    $entries = [
        new ResourceEntry('a', ResourceType::Sheet, 'A', driveId: 'd-1'),
        new ResourceEntry('b', ResourceType::Sheet, 'B', driveId: 'd-1'),
        new ResourceEntry('c', ResourceType::Sheet, 'C', driveId: 'd-1'),
        new ResourceEntry('d', ResourceType::Sheet, 'D', driveId: 'd-1'),
    ];

    $citations = (new SheetSearchMetadataProvider($access, $reader))->citationsFor($context, 'total', $entries);

    expect($calls)->toBe([4, 2, 2])
        ->and($citations)->toHaveKeys(['a', 'b', 'c', 'd']);
});

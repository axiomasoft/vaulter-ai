<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TestOwner;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Enums\Access\InheritanceRestriction;
use Vaulter\Drive\Facades\Vaulter;

uses(OfficeTestCase::class);

test('body search shares bounded projection pages across drives and skips denied hits', function (int $denied, int $pages): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '61');
    $actor = TestActor::query()->create(['name' => 'Reader', 'email' => 'shared-scope@example.test']);
    $first = Vaulter::drive(TestOwner::query()->create(['name' => 'First']))->asSystem('seed');
    $second = Vaulter::drive(TestOwner::query()->create(['name' => 'Second']))->asSystem('seed');
    foreach ([$first, $second] as $drive) {
        $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));
    }

    $body = static fn (int $blocks): array => [
        'type' => 'doc',
        'content' => array_map(static fn (int $i): array => [
            'type' => 'paragraph',
            'attrs' => ['blockId' => "p{$i}"],
            'content' => [['type' => 'text', 'text' => "Obsidian {$i}"]],
        ], range(1, $blocks)),
    ];
    $hidden = $first->folders()->create('Restricted');
    $first->access()->restrictInheritance($hidden->id, InheritanceRestriction::Empty);
    for ($i = 1; $i <= $denied; $i++) {
        Documents::in($first)->create("Secret {$i}", 'vaulter/rich-text', $body(1), $hidden->id);
    }
    $left = Documents::in($first)->create('Left', 'vaulter/rich-text', $body(4));
    $right = Documents::in($second)->create('Right', 'vaulter/rich-text', $body(4));

    $queries = [];
    $this->app->make(VaulterDatabase::class)->connection()->listen(static function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'ai_text_blocks')) {
            $queries[] = $query->sql;
        }
    });

    $context = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'documents', '1', null, $actor);
    $found = $this->app->make(ResourceDirectory::class)->searchCandidates($context, 'obsidian', ResourceType::Text, 2);

    expect(array_column($found, 'resourceId'))->toEqualCanonicalizing([$left->id, $right->id])
        ->and($queries)->toHaveCount($pages);
    foreach ($queries as $sql) {
        expect($sql)->toMatch('/\blimit 24\b/i');
    }
    foreach ($found as $entry) {
        expect(array_column($entry->metadata['search_matches'], 'block_id'))->toBe(['p1', 'p2', 'p3']);
    }
})->with(['one shared page' => [2, 1], 'full page denied' => [8, 2]]);

test('body-text search maps projection hits to nodes without loading any document state', function (): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '61');

    $actor = TestActor::query()->create(['name' => 'Searcher', 'email' => 'cost@example.test']);
    $owner = TestOwner::query()->create(['name' => 'Org Cost']);
    $drive = Vaulter::drive($owner)->asSystem('seed');
    $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));

    $paragraph = static fn (string $text): array => [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'attrs' => ['blockId' => 'p1'],
            'content' => [['type' => 'text', 'text' => $text]],
        ]],
    ];
    for ($i = 1; $i <= 5; $i++) {
        Documents::in($drive)->create("Plain {$i}", 'vaulter/rich-text', $paragraph('Ordinary words only'));
    }
    $match = Documents::in($drive)->create('Target', 'vaulter/rich-text', $paragraph('Contains the needle term in its body'));

    $stateQueries = [];
    $this->app->make(VaulterDatabase::class)->connection()->listen(static function (QueryExecuted $query) use (&$stateQueries): void {
        if (preg_match('/document_(?:revision_)?(?:payloads|sync_states)/', $query->sql) === 1) {
            $stateQueries[] = $query->sql;
        }
    });

    $ctx = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'documents', '1', $drive->snapshot()->id, $actor);
    $res = $this->app->make(Office::class)->handle($ctx, new OfficeRequest(1, OfficeOperation::Search, (object) [
        'query' => 'needle',
        'resource_type' => 'text',
        'limit' => 5,
    ]));

    expect($res->ok)->toBeTrue()
        ->and(array_map(static fn (stdClass $i): string => $i->resource_id, $res->result?->items ?? []))->toBe([$match->id])
        ->and($stateQueries)->toBe([]);
})->group('engine:pgsql');

test('office.search executes O(1) bounded queries across 50+ documents with search_citations and provenance', function (): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '61');
    Config::set('vaulter-ai.profiles.documents.additional_read_selectors', ['search_citations']);

    $actor = TestActor::query()->create(['name' => 'Scale Searcher', 'email' => 'scalesearch@example.test']);
    $owner = TestOwner::query()->create(['name' => 'Org Scale']);
    $drive = Vaulter::drive($owner)->asSystem('seed');
    $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));

    $paragraph = static fn (string $blockId, string $text): array => [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'attrs' => ['blockId' => $blockId],
            'content' => [['type' => 'text', 'text' => $text]],
        ]],
    ];
    for ($i = 1; $i <= 52; $i++) {
        Documents::in($drive)->create("Note {$i}", 'vaulter/rich-text', $paragraph("b{$i}", 'Background reference entry'));
    }
    $target = Documents::in($drive)->create('Target Spec', 'vaulter/rich-text', $paragraph('target-blk', 'Contains quarterly obsidian benchmark token'));

    $totalQueries = 0;
    $stateQueries = 0;
    $this->app->make(VaulterDatabase::class)->connection()->listen(static function (QueryExecuted $query) use (&$totalQueries, &$stateQueries): void {
        if (str_starts_with(strtoupper(trim($query->sql)), 'SELECT')) {
            $totalQueries++;
        }
        if (preg_match('/document_(?:revision_)?(?:payloads|sync_states)/', $query->sql) === 1) {
            $stateQueries++;
        }
    });

    $ctx = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'documents', '1', $drive->snapshot()->id, $actor);
    $res = $this->app->make(Office::class)->handle($ctx, new OfficeRequest(1, OfficeOperation::Search, (object) [
        'query' => 'obsidian',
        'resource_type' => 'text',
        'limit' => 5,
    ]));

    expect($res->ok)->toBeTrue()
        ->and($stateQueries)->toBe(0)
        ->and($totalQueries)->toBeLessThanOrEqual(15);

    $item = $res->result?->items[0] ?? null;
    expect($item)->not->toBeNull()
        ->and($item->resource_id)->toBe($target->id)
        ->and($item->matches)->toBeArray()
        ->and($item->matches[0]->kind)->toBe('document_block')
        ->and($item->matches[0]->block_id)->toBe('target-blk')
        ->and($item->matches[0]->snippet)->toContain('obsidian');

    $validator = $this->app->make(WireValidator::class)->withFeatures(['search_citations']);
    expect($validator->isValidMessage($res->toStdClass()))->toBeTrue();

    $headRow = $this->app->make(VaulterDatabase::class)->connection()
        ->table('v_ai_text_projection_heads')
        ->where('node_id', $target->id)
        ->first(['node_id', 'revision_id', 'publication_state']);
    expect($headRow)->not->toBeNull()
        ->and($headRow->node_id)->toBe($target->id)
        ->and($headRow->revision_id)->not->toBeNull()
        ->and($headRow->publication_state)->toBe('published');
});

test('published-only title search excludes text without a projection head', function (): void {
    $policy = new class implements PublicationVisibilityPolicy
    {
        public ?string $state = null;

        public function allows(CallContext $context, ResourceEntry $resource, string $publicationState): bool
        {
            $this->state = $publicationState;

            return $publicationState === 'published';
        }
    };
    $this->app->instance(PublicationVisibilityPolicy::class, $policy);
    $fixture = new TextCommandFixture($this->app);
    $directory = $this->app->make(ResourceDirectory::class);
    $search = fn () => $directory->searchCandidates($fixture->context, 'Договор', ResourceType::Text, 10);

    expect($search())->toHaveCount(1);
    $this->app->make(VaulterDatabase::class)->connection()
        ->table('v_ai_text_projection_heads')->where('node_id', $fixture->node->id)->delete();

    expect($search())->toBe([])
        ->and($policy->state)->toBe('unknown');
});

test('PublicationVisibilityPolicy filters working drafts out of office.search until checkpointed', function (): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '61');

    $this->app->scoped(PublicationVisibilityPolicy::class, static fn () => new class implements PublicationVisibilityPolicy
    {
        public function allows(CallContext $context, ResourceEntry $resource, string $publicationState): bool
        {
            return $publicationState === 'published';
        }
    });

    $actor = TestActor::query()->create(['name' => 'Published Reader', 'email' => 'pubreader@example.test']);
    $owner = TestOwner::query()->create(['name' => 'Org Pub']);
    $drive = Vaulter::drive($owner)->asSystem('seed');
    $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::WRITER));

    $published = Documents::in($drive)->create('Published Brief', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'attrs' => ['blockId' => 'p1'],
            'content' => [['type' => 'text', 'text' => 'Shared sapphire milestone']],
        ]],
    ]);

    $draft = Documents::in($drive)->create('Working Brief', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'attrs' => ['blockId' => 'p1'],
            'content' => [['type' => 'text', 'text' => 'Initial text']],
        ]],
    ]);
    Documents::in($drive)->update($draft->id, [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'attrs' => ['blockId' => 'p1'],
            'content' => [['type' => 'text', 'text' => 'Uncheckpointed sapphire edit']],
        ]],
    ]);

    $ctx = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'documents', '1', $drive->snapshot()->id, $actor);
    $office = $this->app->make(Office::class);

    $firstSearch = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Search, (object) [
        'query' => 'sapphire',
        'resource_type' => 'text',
        'limit' => 10,
    ]));
    expect($firstSearch->ok)->toBeTrue()
        ->and(array_map(static fn (stdClass $i): string => $i->resource_id, $firstSearch->result?->items ?? []))
        ->toBe([$published->id]);

    Documents::in($drive)->snapshot($draft->id, 'Ready for release');

    $afterCheckpoint = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Search, (object) [
        'query' => 'sapphire',
        'resource_type' => 'text',
        'limit' => 10,
    ]));
    $ids = array_map(static fn (stdClass $i): string => $i->resource_id, $afterCheckpoint->result?->items ?? []);
    sort($ids);
    $expected = [$draft->id, $published->id];
    sort($expected);
    expect($ids)->toBe($expected);
});

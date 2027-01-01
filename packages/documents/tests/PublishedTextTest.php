<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy;
use Vaulter\Ai\Core\Contracts\PublishedEditionPolicy;
use Vaulter\Ai\Core\Contracts\PublishedRevisionPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Data\PublishedRevision;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Documents\Read\TextReader;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

function publicationSearch(CallContext $context, string $query, array $extra = []): OfficeResponse
{
    return app(Office::class)->handle($context, new OfficeRequest(1, OfficeOperation::Search,
        (object) (['query' => $query, 'resource_type' => 'text'] + $extra)));
}

function publicationRead(CallContext $context, string $id, string $blockId = 'p42'): OfficeResponse
{
    return app(Office::class)->handle($context, new OfficeRequest(1, OfficeOperation::Read,
        (object) ['resource_id' => $id, 'selector' => (object) ['kind' => 'text_block', 'block_id' => $blockId]]));
}

test('published profile without a revision policy fails closed while the private workspace keeps its default', function (): void {
    $fixture = new TextCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.reader.publication', 'published');
    $reader = new CallContext('61', 'default', $fixture->context->effectiveSubject, 'reader', driveId: $fixture->context->driveId, actor: $fixture->actor);

    expect(publicationSearch($reader, 'working')->errorCode)->toBe(ErrorCode::InvalidInput)
        ->and(publicationRead($reader, $fixture->node->id)->errorCode)->toBe(ErrorCode::InvalidInput)
        ->and(publicationSearch($fixture->context, 'working')->result->items)->toHaveCount(1)
        ->and(publicationRead($fixture->context, $fixture->node->id)->ok)->toBeTrue();

    $this->artisan('office:check-publications')->expectsOutputToContain('reader')->assertFailed();
});

final class AudienceReleases implements PublishedRevisionPolicy
{
    /** @var array<string, PublishedRevision> */
    public array $releases = [];

    public bool $visible = true;

    public function allows(CallContext $context, ResourceEntry $resource, string $publicationState): bool
    {
        return $context->profile !== 'reader' || ($this->visible && $publicationState === 'published');
    }

    public function publicationCandidates(CallContext $context, string $driveId, string $query): iterable
    {
        foreach ($this->releases as $release) {
            yield $release->nodeId;
        }
    }

    public function publication(CallContext $context, string $driveId, string $nodeId): ?PublishedRevision
    {
        return $this->releases[$nodeId] ?? null;
    }
}

final readonly class PublicationFixture
{
    public TextCommandFixture $working;

    public AudienceReleases $host;

    public CallContext $reader;

    public string $grantId;

    public function __construct()
    {
        Config::set('vaulter-ai.profiles.reader', ['publication' => 'published', 'additional_read_selectors' => ['search_citations']]);
        Config::set('vaulter-ai.profiles.documents.additional_read_selectors', ['search_citations']);
        $this->host = new AudienceReleases;
        app()->instance(PublicationVisibilityPolicy::class, $this->host);
        $this->working = new TextCommandFixture(app());
        $actor = TestActor::query()->create(['name' => 'Reader', 'email' => 'read@example.test']);
        $drive = $this->working->drive;
        $grant = $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));
        $this->grantId = $grant->id;
        $this->reader = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'reader', driveId: $drive->snapshot()->id, actor: $actor);
        $this->release($this->working->node->id, 'A release');
    }

    public function release(string $nodeId, string $title): void
    {
        $revision = Documents::in($this->working->drive)->content($nodeId)->headRevisionId;
        $this->host->releases[$nodeId] = new PublishedRevision($nodeId, $revision, $title);
    }

    public function draft(): void
    {
        $this->working->edit('p42', static fn (): array => [['type' => 'text', 'text' => 'confidential beta']]);
    }
}

test('published copy and workspace address the same block through distinct revisions and ACLs', function (): void {
    $fixture = new PublicationFixture;
    $node = $fixture->working->node->id;
    $reader = $fixture->reader;
    $editor = $fixture->working->context;
    $initial = publicationRead($reader, $node);
    expect($initial->ok)->toBeTrue();
    $fixture->draft();

    $public = publicationSearch($reader, 'working');
    $private = publicationSearch($editor, 'beta');
    expect($public->result->items)->toHaveCount(1)
        ->and($private->result->items)->toHaveCount(1)
        ->and(publicationSearch($reader, 'beta')->result->items)->toBe([])
        ->and(publicationSearch($reader, 'Договор')->result->items)->toBe([])
        ->and(publicationSearch($editor, 'working')->result->items)->toBe([]);
    $citation = $public->result->items[0];
    $draft = $private->result->items[0];
    expect($citation->resource_id)->not->toBe($node)
        ->and($citation->title)->toBe('A release')
        ->and($citation->matches[0]->snippet)->toContain('working')
        ->and($draft->resource_id)->toBe($node)
        ->and($draft->matches[0]->snippet)->toContain('confidential beta')
        ->and(publicationRead($editor, $node)->result->data->segments[0]->text)->toBe('confidential beta');
    foreach ([$node, $citation->resource_id] as $id) {
        $response = publicationRead($reader, $id, $citation->matches[0]->block_id);
        expect($response->result->data)->toEqual($initial->result->data)
            ->and($response->result->marker)->toEqual($initial->result->marker)
            ->and(json_encode($response))->not->toContain('confidential');
    }
    expect(publicationRead($editor, $citation->resource_id)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and(app(ResourceDirectory::class)->findAccessible($reader, $node)->isReadOnly())->toBeTrue()
        ->and(app(ResourceDirectory::class)->findAccessible($reader, $node, 'edit'))->toBeNull();

    $this->artisan('office:check-publications')->expectsOutputToContain('reader published')->assertSuccessful();
});

test('revocation closes an existing citation, title, direct read and frozen page across delayed indexing', function (): void {
    $fixture = new PublicationFixture;
    $reader = $fixture->reader;
    $drive = $fixture->working->drive;
    $node = $fixture->working->node->id;
    $second = Documents::in($drive)->create('Second node', 'vaulter/rich-text', $fixture->working->snapshot()->content->toArray());
    $fixture->release($second->id, 'Z release');
    $first = publicationSearch($reader, 'working', ['limit' => 1])->result;
    expect($first->truncated)->toBeTrue();
    $citation = $first->items[0];
    $page = ['cursor' => $first->next_cursor, 'limit' => 1];
    expect(publicationSearch($reader, 'working', $page)->result->items[0]->matches[0]->snippet)->toContain('working');

    Config::set('vaulter-ai-documents.projection.auto_index', false);
    $fixture->draft();
    $heads = app(VaulterDatabase::class)->connection()->table('v_ai_text_projection_heads')->where('node_id', $node);
    expect($heads->value('publication_state'))->toBe('published')
        ->and(publicationRead($reader, $citation->resource_id)->ok)->toBeTrue()
        ->and(publicationSearch($reader, 'beta')->result->items)->toBe([]);
    $editor = $fixture->working->context;
    $pending = publicationSearch($editor, 'working');
    expect(array_column($pending->result->items, 'resource_id'))->toBe([$second->id])
        ->and(publicationRead($editor, $node)->errorCode)->toBe(ErrorCode::ProjectionPending);
    Config::set('vaulter-ai-documents.read.live_fallback_on_lag', true);
    expect(publicationRead($editor, $node)->result->data->segments[0]->text)->toBe('confidential beta');
    $drive->access()->revoke($drive->root()->id, $fixture->grantId);

    foreach (['paused', 'caught-up'] as $phase) {
        if ($phase === 'caught-up') {
            $this->artisan('vaulter:relay', ['--once' => true])->assertSuccessful();
            expect($heads->value('publication_state'))->toBe('draft')
                ->and(publicationSearch($fixture->working->context, 'beta')->result->items)->toHaveCount(1);
        }
        foreach ([$node, $citation->resource_id] as $id) {
            $denied = publicationRead($reader, $id, $citation->matches[0]->block_id);
            expect($denied->errorCode)->toBe(ErrorCode::ResourceUnavailable)
                ->and($denied->result)->toBeNull()
                ->and(json_encode($denied))->not->toContain('working', 'beta', 'A release');
        }
        foreach ([publicationSearch($reader, 'working'), publicationSearch($reader, 'beta'), publicationSearch($reader, 'release'), publicationSearch($reader, 'working', $page)] as $hidden) {
            expect($hidden->result)->toEqual((object) ['items' => [], 'truncated' => false, 'next_cursor' => null]);
        }
    }
});

test('a later checkpoint does not replace a host release and withdrawn revisions never fall back to working text', function (): void {
    $fixture = new PublicationFixture;
    $reader = $fixture->reader;
    $node = $fixture->working->node->id;
    $citation = publicationSearch($reader, 'working')->result->items[0];
    $outline = static fn (array $input = []) => $fixture->working->call(OfficeOperation::Read,
        ['selector' => (object) ['kind' => 'text_outline'], 'limit' => 1] + $input, $reader);
    $first = $outline();
    expect($first->result->truncated)->toBeTrue();
    $fixture->draft();
    Documents::in($fixture->working->drive)->snapshot($node, 'Checkpoint B');
    $next = ['cursor' => $first->result->next_cursor];
    expect($outline($next)->ok)->toBeTrue()
        ->and(publicationSearch($reader, 'beta')->result->items)->toBe([])
        ->and(publicationRead($reader, $citation->resource_id)->ok)->toBeTrue();
    $fixture->release($node, 'B release');
    expect(publicationRead($reader, $citation->resource_id)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($outline($next)->errorCode)->toBe(ErrorCode::CursorExpired)
        ->and(publicationRead($reader, $node)->result->data->segments[0]->text)->toBe('confidential beta')
        ->and(publicationSearch($reader, 'working')->result->items)->toBe([]);
    $fixture->host->visible = false;
    expect(publicationRead($reader, $node)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and(publicationSearch($reader, 'release')->result->items)->toBe([]);
    $fixture->host->visible = true;
    $fixture->host->releases[$node] = new PublishedRevision($node, '99999', 'Missing release');
    expect(publicationRead($reader, $node)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and(publicationSearch($reader, 'release')->result->items)->toBe([]);
});

test('hidden headings and a changed content policy cannot escape through a path or a frozen page', function (): void {
    $fixture = new PublicationFixture;
    $reader = $fixture->reader;
    $second = Documents::in($fixture->working->drive)->create('Another', 'vaulter/rich-text', $fixture->working->snapshot()->content->toArray());
    $fixture->release($second->id, 'Z release');
    $page = publicationSearch($reader, 'working', ['limit' => 1])->result;
    $cursor = ['cursor' => $page->next_cursor];
    $workspace = new CallContext('61', 'default', $reader->effectiveSubject, 'documents', driveId: $reader->driveId, actor: $reader->actor);
    expect(publicationSearch($workspace, 'working', $cursor)->errorCode)->toBe(ErrorCode::CursorExpired);

    Config::set('vaulter-ai.profiles.reader.content_protection.hidden_types', ['heading']);
    $citation = publicationSearch($reader, 'working')->result->items[0];
    $outline = $fixture->working->call(OfficeOperation::Read, ['selector' => (object) ['kind' => 'text_outline']], $reader);
    expect(publicationSearch($reader, 'Расчёты')->result->items)->toBe([])
        ->and($citation->matches[0]->ordinal)->toBe(0)
        ->and($citation->matches[0])->not->toHaveProperty('path')
        ->and($outline->result->data->blocks[0]->path)->toBe([]);

    Config::set('vaulter-ai.profiles.reader.content_protection.hidden_types', ['paragraph']);
    expect(publicationSearch($reader, 'working', $cursor)->result)->toEqual((object) ['items' => [], 'truncated' => false, 'next_cursor' => null])
        ->and(publicationRead($reader, $citation->resource_id)->errorCode)->toBe(ErrorCode::ResourceUnavailable);
});

test('host withdrawal closes stale index candidates, direct id, and citation even with Drive write permission', function (): void {
    $fixture = new PublicationFixture;
    $working = $fixture->working;
    $actor = $working->context;
    $reader = new CallContext('61', 'default', $actor->effectiveSubject, 'reader', driveId: $actor->driveId, actor: $actor->actor);
    Config::set('vaulter-ai.profiles.reader.commands', ['text.replace_exact@1']);
    $citation = publicationSearch($reader, 'working')->result->items[0];
    expect(app(ResourceDirectory::class)->findAccessible($reader, $working->node->id, 'edit'))->toBeNull()
        ->and($working->call(OfficeOperation::Describe, ['command' => 'text.replace_exact@1'], $reader)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($working->call(OfficeOperation::Read, ['selector' => (object) ['kind' => 'text_block', 'block_id' => 'p42'], 'after_receipt' => 'receipt-1'], $reader)->ok)->toBeFalse();
    $fixture->host->visible = false;
    expect(publicationSearch($reader, 'working')->result)->toEqual((object) ['items' => [], 'truncated' => false, 'next_cursor' => null])
        ->and(publicationRead($reader, $working->node->id)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and(publicationRead($reader, $citation->resource_id)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and(publicationRead($actor, $working->node->id)->ok)->toBeTrue();
});

test('the edition service can authorize a viewer without Drive access to either the source or its private copy', function (): void {
    Config::set('vaulter-ai.profiles.reader', ['publication' => 'published', 'additional_read_selectors' => ['search_citations']]);
    $text = new TextCommandFixture($this->app);
    $viewer = TestActor::query()->create(['name' => 'Subscriber', 'email' => 'subscriber@example.test']);
    $reader = new CallContext('61', 'default', 'user/'.$viewer->getKey(), 'reader', driveId: $text->context->driveId, actor: $viewer);
    $copy = Documents::in($text->drive)->create('Private holding copy', 'vaulter/rich-text', $text->snapshot()->content->toArray());
    $checkpoint = Documents::in($text->drive)->content($copy);
    $release = new PublishedRevision('public.edition.'.Str::uuid(), $checkpoint->headRevisionId, 'Public terms');
    $policy = new class($text, $copy->id, $viewer, $release) implements PublishedEditionPolicy
    {
        public bool $withdrawn = false;

        public function __construct(
            private readonly TextCommandFixture $text,
            private readonly string $copyId,
            private readonly TestActor $viewer,
            private readonly PublishedRevision $release,
        ) {}

        public function allows(CallContext $context, ResourceEntry $resource, string $publicationState): bool
        {
            return $publicationState === 'published';
        }

        public function publicationCandidates(CallContext $context, string $driveId, string $query): iterable
        {
            yield $this->release->nodeId;
        }

        public function publication(CallContext $context, string $driveId, string $nodeId): ?PublishedRevision
        {
            return $nodeId === $this->release->nodeId ? $this->release : null;
        }

        public function readEdition(CallContext $context, string $driveId, PublishedRevision $edition): ?array
        {
            if ($this->withdrawn || $context->actor !== $this->viewer || $driveId !== $this->text->context->driveId || $edition !== $this->release) {
                return null;
            }
            $publisher = $this->text->drive->actingAs($this->text->actor);
            $copy = Documents::in($publisher)->content($this->copyId, $edition->revisionId);

            return ['id' => $edition->nodeId, 'content' => $copy->content->toArray(), 'attachment' => false];
        }
    };
    $this->app->instance(PublicationVisibilityPolicy::class, $policy);
    $text->edit('p42', static fn (): array => [['type' => 'text', 'text' => 'Unreleased update']]);
    $workspace = new CallContext('61', 'default', $reader->effectiveSubject, driveId: $reader->driveId, actor: $viewer);
    foreach ([$copy->id, $text->node->id] as $privateId) {
        expect(publicationRead($workspace, $privateId)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
            ->and(publicationRead($reader, $privateId)->errorCode)->toBe(ErrorCode::ResourceUnavailable);
    }
    $citation = publicationSearch($reader, 'working')->result->items[0];
    expect(publicationSearch($reader, 'unreleased')->result->items)->toBe([])
        ->and(publicationRead($reader, $release->nodeId)->ok)->toBeTrue()
        ->and(publicationRead($reader, $citation->resource_id)->toJson())->toContain('working')
        ->and(json_encode($citation))->not->toContain($text->node->id, $copy->id);
    $policy->withdrawn = true;
    expect(publicationSearch($reader, 'working')->result->items)->toBe([])
        ->and(publicationRead($reader, $citation->resource_id)->errorCode)->toBe(ErrorCode::ResourceUnavailable);
});

test('AI01 host-capabilities fixture published case excludes documents without a published revision', function (): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/host-capabilities.json'), true, flags: JSON_THROW_ON_ERROR);
    $publishedCase = null;
    foreach ($fixture['cases'] as $case) {
        if ($case['id'] === 'published_missing_revision') {
            $publishedCase = $case;
            break;
        }
    }
    expect($publishedCase)->not->toBeNull()
        ->and($publishedCase['publication'])->toBe('published')
        ->and($publishedCase['has_published_revision'])->toBeFalse()
        ->and($publishedCase['expected_commands'])->toBe([]);
});

test('protected projected, published and live outlines agree when a hidden heading closes the previous section', function (): void {
    $fixture = new PublicationFixture;
    $working = $fixture->working;
    Config::set('vaulter-ai.content_protection.rules', [
        ['mode' => 'hidden', 'attribute' => 'blockId', 'values' => ['h-42', 'h-claims']],
    ]);
    $outline = static function (CallContext $context, ?string $query = null) use ($working): array {
        $response = $working->call(OfficeOperation::Read, [
            'selector' => (object) ['kind' => 'text_outline', ...($query === null ? [] : ['query' => $query])],
        ], $context);
        expect($response->ok)->toBeTrue();

        return array_column($response->result->data->blocks, 'path', 'block_id');
    };

    $expected = ['h-calc' => ['Расчёты'], 'p42' => ['Расчёты'], 'h-71' => ['7.1'], 'p71' => ['7.1']];
    foreach ([$working->context, $fixture->reader] as $context) {
        expect($outline($context))->toBe($expected)
            ->and($outline($context, 'оплаты'))->toBe([])
            ->and($outline($context, 'Расчёты working'))->toBe(['p42' => ['Расчёты']])
            ->and(publicationRead($context, $working->node->id)->toJson())->not->toContain('оплаты');
    }

    Config::set('vaulter-ai-documents.read.live_fallback_on_lag', true);
    Config::set('vaulter-ai-documents.projection.auto_index', false);
    $fixture->draft();
    expect($outline($working->context))->toBe($expected)
        ->and($outline($working->context, 'оплаты'))->toBe([]);
});

test('resource protection hides blocks on published copies and live snapshot fallback', function (bool $published): void {
    if ($published) {
        $fixture = new PublicationFixture;
        $context = $fixture->reader;
        $nodeId = $fixture->working->node->id;
    } else {
        $fixture = new TextCommandFixture($this->app);
        $context = $fixture->context;
        $nodeId = $fixture->node->id;
        Config::set('vaulter-ai-documents.read.live_fallback_on_lag', true);
        app(VaulterDatabase::class)->connection()->table('v_ai_text_projection_heads')->delete();
    }

    $entry = app(ResourceDirectory::class)->findAccessible($context, $nodeId);
    $protected = new ResourceEntry(...['metadata' => $entry->metadata + [
        'content_protection' => ['rules' => [['mode' => 'hidden', 'attribute' => 'blockId', 'value' => 'p42']]],
    ]] + (array) $entry);
    $reader = app(TextReader::class);
    $outline = static fn (ResourceEntry $resource): array => array_column(
        $reader->read($context, $resource, (object) ['kind' => 'text_outline'], null, null, null)->data->blocks, 'block_id',
    );

    expect($outline($entry))->toContain('p42')
        ->and($outline($protected))->toContain('p71')->not->toContain('p42');
})->with(['published release' => true, 'live fallback' => false]);

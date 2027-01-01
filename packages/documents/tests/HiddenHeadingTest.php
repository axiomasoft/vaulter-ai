<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Documents\Host\PublishedText;
use Vaulter\Ai\Documents\Projection\IndexText;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Ai\Documents\Projection\TextProjectionReader;
use Vaulter\Ai\Documents\Writing\TextReplacement;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Database\VaulterDatabase;

uses(OfficeTestCase::class);

test('section paths and legacy projection rows protect hidden headings until a same-position rebuild', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $resource = app(ResourceDirectory::class)->findAccessible($fixture->context, $fixture->node->id);
    $snapshot = $fixture->snapshot();
    $document = $snapshot->content->toArray();
    $outline = static fn () => $fixture->call(OfficeOperation::Read, [
        'selector' => (object) ['kind' => 'text_outline', 'query' => 'working'],
    ])->result->data->blocks[0]->path;
    $connection = app(VaulterDatabase::class)->connection();
    $row = $connection->table('v_ai_text_blocks')->where('block_id', 'p42');
    expect(json_decode($row->value('heading_block_ids'), true))->toBe(['h-calc', 'h-42'])
        ->and($outline())->toBe(['Расчёты', '4.2 Срок оплаты'])
        ->and(TextReplacement::sectionPathFor($document, 'p42'))->toBe($outline());

    Config::set('vaulter-ai.content_protection.rules', [['mode' => 'hidden', 'attribute' => 'level', 'value' => 2]]);
    expect(TextReplacement::sectionPathFor($document, 'p42', ContentProtectionPolicy::resolve($fixture->context, $resource)))->toBe(['Расчёты'])
        ->and($outline())->toBe(['Расчёты']);

    $row->update(['heading_block_ids' => null]);
    $connection->table('v_ai_text_projection_heads')->update(['projector_version' => 1]);
    expect($outline())->toBe([]);
    expect(app(IndexText::class)->publishSnapshot(61, 'default', $snapshot))->toBeString()
        ->and($outline())->toBe(['Расчёты']);
});

test('hidden search hits cannot confirm a phrase or crowd visible citations out of the match limit', function (bool $citations): void {
    Config::set('vaulter-ai.profiles.documents.additional_read_selectors', $citations ? ['search_citations'] : []);
    $fixture = new TextCommandFixture($this->app, document: [
        'type' => 'doc',
        'content' => [
            ['type' => 'heading', 'attrs' => ['blockId' => 'public', 'level' => 1], 'content' => [['type' => 'text', 'text' => 'Public']]],
            ['type' => 'heading', 'attrs' => ['blockId' => 'hidden', 'level' => 2], 'content' => [['type' => 'text', 'text' => 'Secret shared']]],
            ['type' => 'paragraph', 'attrs' => ['blockId' => 'private'], 'content' => [['type' => 'text', 'text' => 'Classified shared']]],
            ['type' => 'paragraph', 'attrs' => ['blockId' => 'empty']],
            ['type' => 'paragraph', 'attrs' => ['blockId' => 'visible'], 'content' => [['type' => 'text', 'text' => 'Visible shared']]],
        ],
    ]);
    $search = static function (string $query) use ($fixture): array {
        $response = app(Office::class)->handle($fixture->context, new OfficeRequest(1, OfficeOperation::Search,
            (object) ['query' => $query, 'resource_type' => 'text']));
        expect($response->ok)->toBeTrue();

        return $response->result->items;
    };
    expect($search('Secret'))->toHaveCount(1);
    Config::set('vaulter-ai.content_protection.rules', [
        ['mode' => 'hidden', 'attribute' => 'blockId', 'values' => ['hidden', 'private']],
    ]);
    expect($search('Secret'))->toBe([])
        ->and($search('Classified'))->toBe([])
        ->and($search('Secret Visible'))->toBe([]);
    $items = $search('shared');
    expect($items)->toHaveCount(1);
    if ($citations) {
        expect(array_column($items[0]->matches, 'block_id'))->toBe(['visible'])
            ->and($items[0]->matches[0]->path)->toBe(['Public'])
            ->and($items[0]->matches[0]->snippet)->toBe('Visible shared');
    } else {
        expect($items[0])->not->toHaveProperty('matches');
    }
    $outline = $fixture->call(OfficeOperation::Read, ['selector' => (object) ['kind' => 'text_outline']]);
    expect($outline->ok)->toBeTrue()
        ->and($outline->toJson())->not->toContain('Secret', 'Classified');
})->with([true, false]);

test('a hidden exact word cannot turn a visible prefix into a search hit', function (): void {
    $fixture = new TextCommandFixture($this->app, document: [
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'attrs' => ['blockId' => 'visible'], 'content' => [['type' => 'text', 'text' => 'secretary']]],
            ['type' => 'paragraph', 'attrs' => ['blockId' => 'private'], 'content' => [['type' => 'text', 'text' => 'secret']]],
        ],
    ]);
    Config::set('vaulter-ai.content_protection.rules', [['mode' => 'hidden', 'attribute' => 'blockId', 'value' => 'private']]);
    $search = static fn (string $query) => app(Office::class)->handle($fixture->context, new OfficeRequest(
        1, OfficeOperation::Search, (object) ['query' => $query, 'resource_type' => 'text'],
    ))->result->items;
    expect($search('secret'))->toBe([])
        ->and($search('secretary'))->toHaveCount(1);
});

test('visible legacy headings survive unrelated hidden blocks across working, projected and published paths', function (bool $hiddenHeading): void {
    $document = [
        'type' => 'doc',
        'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Legacy']]],
            ['type' => 'paragraph', 'attrs' => ['blockId' => 'visible'], 'content' => [['type' => 'text', 'text' => 'Body']]],
            ['type' => 'paragraph', 'attrs' => ['blockId' => 'private'], 'content' => [['type' => 'text', 'text' => 'Hidden']]],
        ],
    ];
    if ($hiddenHeading) {
        array_splice($document['content'], 1, 0, [[
            'type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Restricted']],
        ]]);
    }
    $fixture = new TextCommandFixture($this->app, document: $document);
    $row = app(VaulterDatabase::class)->connection()->table('v_ai_text_blocks')->where('block_id', 'visible');
    // Document creation assigns IDs automatically. Simulate a projection built from the legacy AST.
    $row->update(['heading_block_ids' => $hiddenHeading ? '[null,null]' : '[null]']);
    Config::set('vaulter-ai.content_protection.rules', [
        ['mode' => 'hidden', 'attribute' => 'blockId', 'value' => 'private'],
        ['mode' => 'hidden', 'attribute' => 'level', 'value' => 2],
    ]);
    $resource = app(ResourceDirectory::class)->findAccessible($fixture->context, $fixture->node->id);
    $policy = ContentProtectionPolicy::resolve($fixture->context, $resource);
    $blocks = (new RichTextBlockExtractor)->extract($document, $policy);
    $outline = app(TextProjectionReader::class)->readOutline(
        $fixture->context, 61, 'default', $row->value('document_id'), $fixture->node->id, 'Body', 10, null,
        RichTextBlockExtractor::hiddenBlockIds($document, $policy),
        $hiddenHeading ? array_column($blocks, 'headingPath', 'blockId') : [],
    );
    expect(TextReplacement::sectionPathFor($document, 'visible', $policy))->toBe(['Legacy'])
        ->and($outline['blocks'][0]['path'])->toBe(['Legacy'])
        ->and(app(PublishedText::class)->blocks($fixture->context, $document, $resource)[0]->headingPath)->toBe(['Legacy']);
})->with([false, true]);

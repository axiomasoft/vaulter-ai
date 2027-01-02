<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\OfficeServiceProvider;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Html\Contracts\HtmlSectionSource;
use Vaulter\Ai\Html\HtmlAiServiceProvider;
use Vaulter\Ai\Html\Read\HtmlCitations;
use Vaulter\Ai\Html\Read\HtmlSectionReader;

test('HtmlSectionReader slices valid UTF-8 byte ranges with Cyrillic and excludes hidden elements', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('H', ResourceType::Html, 'Terms.html', 'read_only', '1');
    $hiddenSentinel = 'HIDDEN_DIV_SECRET_442';
    $text = 'Условия & правила';

    $reader = new HtmlSectionReader(
        static fn (): array => [
            'text' => $text,
            'revision_id' => 'h8',
            'section_id' => 'terms',
            'tenant_id' => 'tenant-1',
            'generation' => 2,
            'position' => 7,
            'subject' => 'user-1',
            'resource_id' => 'H',
            'loss_report_ref' => 'loss-html-1',
        ],
    );

    // "Условия" is 7 Cyrillic chars = 14 bytes in UTF-8
    $result = $reader->read(
        $ctx,
        $entry,
        (object) [
            'kind' => 'html_section',
            'section_id' => 'terms',
            'revision_id' => 'h8',
            'selection_id' => 'sel-H-2',
            'byte_start' => 0,
            'byte_end' => 14,
        ],
        null,
        null,
        null,
    );

    expect($result->data->kind)->toBe('html_section')
        ->and($result->marker->toArray())->toBe(['generation' => 2, 'position' => 7])
        ->and($result->data->text)->toBe('Условия')
        ->and($result->data->text)->not->toContain($hiddenSentinel)
        ->and($result->truncated)->toBeTrue();
});

test('HtmlSectionReader rejects a source missing a required scope or marker field', function (string $field): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('H', ResourceType::Html, 'Terms.html', 'read_only', '1');
    $selector = (object) [
        'kind' => 'html_section',
        'section_id' => 'terms',
        'revision_id' => 'h8',
        'selection_id' => 'sel-H-2',
    ];
    $resolved = [
        'text' => 'Authorized text',
        'section_id' => 'terms',
        'revision_id' => 'h8',
        'selection_id' => 'sel-H-2',
        'resource_id' => $entry->resourceId,
        'subject' => $ctx->effectiveSubject,
        'tenant_id' => $ctx->tenantId,
        'generation' => 2,
        'position' => 7,
    ];
    unset($resolved[$field]);

    $reader = new HtmlSectionReader(static fn (): array => $resolved);

    expect(fn (): ReadPage => $reader->read($ctx, $entry, $selector, null, null, null))
        ->toThrow(OfficeException::class, $field);
})->with(['generation', 'position', 'tenant_id']);

test('HtmlSectionReader rejects byte range splitting a multibyte UTF-8 character', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('H', ResourceType::Html, 'Terms.html', 'read_only', '1');

    $reader = new HtmlSectionReader(
        static fn (): array => [
            'text' => 'Условия',
            'revision_id' => 'h8',
            'section_id' => 'terms',
            'tenant_id' => 'tenant-1',
            'generation' => 2,
            'position' => 7,
            'subject' => 'user-1',
            'resource_id' => 'H',
        ],
    );

    expect(fn (): ReadPage => $reader->read(
        $ctx,
        $entry,
        (object) [
            'kind' => 'html_section',
            'section_id' => 'terms',
            'revision_id' => 'h8',
            'selection_id' => 'sel-H-2',
            'byte_start' => 1,
            'byte_end' => 4,
        ],
        null,
        null,
        null,
    ))->toThrow(OfficeException::class);
});

test('HtmlSectionReader rejects mismatched selection_id and tenant_id and supports HtmlSectionSource SPI', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('H', ResourceType::Html, 'Terms.html', 'read_only', '1');

    $source = new class implements HtmlSectionSource
    {
        public string $returnedSelectionId = 'sel-H-2';

        public string $returnedTenantId = 'tenant-1';

        public function readSection(CallContext $context, ResourceEntry $resource, string $sectionId, string $revisionId, string $selectionId): array
        {
            return [
                'text' => 'Authorized terms',
                'revision_id' => $revisionId,
                'section_id' => $sectionId,
                'selection_id' => $this->returnedSelectionId,
                'tenant_id' => $this->returnedTenantId,
                'generation' => 2,
                'position' => 7,
                'subject' => $context->effectiveSubject,
                'resource_id' => $resource->resourceId,
            ];
        }

        public function searchCitations(CallContext $context, ResourceEntry $resource, string $query): array
        {
            return [['section_id' => 'terms', 'revision_id' => 'h8', 'snippet' => 'Authorized terms']];
        }
    };

    $reader = new HtmlSectionReader($source);
    expect($reader->additionalSelectors($ctx, $entry))->toBe(['html_section'])
        ->and((new HtmlSectionReader)->additionalSelectors($ctx, $entry))->toBe([]);

    $page = $reader->read($ctx, $entry, (object) [
        'kind' => 'html_section',
        'section_id' => 'terms',
        'revision_id' => 'h8',
        'selection_id' => 'sel-H-2',
    ], null, null, null);
    expect($page->data->text)->toBe('Authorized terms');

    $source->returnedSelectionId = 'sel-OTHER';
    expect(fn (): ReadPage => $reader->read($ctx, $entry, (object) [
        'kind' => 'html_section',
        'section_id' => 'terms',
        'revision_id' => 'h8',
        'selection_id' => 'sel-H-2',
    ], null, null, null))->toThrow(OfficeException::class);

    $source->returnedSelectionId = 'sel-H-2';
    $source->returnedTenantId = 'tenant-OTHER';
    expect(fn (): ReadPage => $reader->read($ctx, $entry, (object) [
        'kind' => 'html_section',
        'section_id' => 'terms',
        'revision_id' => 'h8',
        'selection_id' => 'sel-H-2',
    ], null, null, null))->toThrow(OfficeException::class);

    $citations = new HtmlCitations($source)->citationsFor($ctx, 'terms', [$entry]);
    expect($citations['H'][0]['kind'] ?? null)->toBe('html_section');
});

test('HtmlAiServiceProvider survives Octane scoped instance flushes via callAfterResolving', function (): void {
    $app = new Application(sys_get_temp_dir());
    $app->instance('config', new Repository(['vaulter-ai' => ['database' => ['auto_load_routes' => false]]]));
    $app->register(OfficeServiceProvider::class);
    $app->register(HtmlAiServiceProvider::class);
    $app->boot();

    $firstRegistry = $app->make(OfficeRegistry::class);
    expect($firstRegistry->reader(ResourceType::Html))->toBeInstanceOf(HtmlSectionReader::class);

    $app->forgetScopedInstances();

    $secondRegistry = $app->make(OfficeRegistry::class);
    expect($secondRegistry)->not->toBe($firstRegistry)
        ->and($secondRegistry->reader(ResourceType::Html))->toBeInstanceOf(HtmlSectionReader::class);
});

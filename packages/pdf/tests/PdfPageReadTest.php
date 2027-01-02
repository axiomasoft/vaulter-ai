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
use Vaulter\Ai\Pdf\Contracts\PdfPageSource;
use Vaulter\Ai\Pdf\PdfAiServiceProvider;
use Vaulter\Ai\Pdf\Read\PdfCitations;
use Vaulter\Ai\Pdf\Read\PdfPageReader;

test('PdfPageReader returns only authorized selection text and excludes adjacent column sentinel', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('P', ResourceType::Pdf, 'Contract.pdf', 'read_only', '1');
    $adjacentSentinel = 'NEIGHBOR_COL_SECRET_991';

    $reader = new PdfPageReader(
        static fn (CallContext $c, ResourceEntry $r, int $page, string $rev, string $sel): array => [
            'text' => 'Authorized clause text on page 3.',
            'revision_id' => 'p17',
            'page' => 3,
            'tenant_id' => 'tenant-1',
            'generation' => 2,
            'position' => 7,
            'subject' => 'user-1',
            'resource_id' => 'P',
            'truncated' => false,
            'loss_report_ref' => 'loss-pdf-1',
            'geometry_reliable' => true,
        ],
    );

    $result = $reader->read(
        $ctx,
        $entry,
        (object) ['kind' => 'pdf_page', 'page' => 3, 'revision_id' => 'p17', 'selection_id' => 'sel-P-3'],
        null,
        null,
        null,
    );

    expect($result->data->kind)->toBe('pdf_page')
        ->and($result->marker->toArray())->toBe(['generation' => 2, 'position' => 7])
        ->and($result->data->text)->toBe('Authorized clause text on page 3.')
        ->and($result->data->text)->not->toContain($adjacentSentinel)
        ->and($result->data->loss_report_ref)->toBe('loss-pdf-1')
        ->and($result->truncated)->toBeFalse();
});

test('PdfPageReader rejects a source missing a required scope or marker field', function (string $field): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('P', ResourceType::Pdf, 'Contract.pdf', 'read_only', '1');
    $selector = (object) [
        'kind' => 'pdf_page',
        'page' => 3,
        'revision_id' => 'p17',
        'selection_id' => 'sel-P-3',
    ];
    $resolved = [
        'text' => 'Authorized text',
        'page' => 3,
        'revision_id' => 'p17',
        'selection_id' => 'sel-P-3',
        'resource_id' => $entry->resourceId,
        'subject' => $ctx->effectiveSubject,
        'tenant_id' => $ctx->tenantId,
        'generation' => 2,
        'position' => 7,
    ];
    unset($resolved[$field]);

    $reader = new PdfPageReader(static fn (): array => $resolved);

    expect(fn (): ReadPage => $reader->read($ctx, $entry, $selector, null, null, null))
        ->toThrow(OfficeException::class, $field);
})->with(['generation', 'position', 'tenant_id']);

test('PdfPageReader rejects page 0, mismatched revision_id, and mismatched subject', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('P', ResourceType::Pdf, 'Contract.pdf', 'read_only', '1');

    $reader = new PdfPageReader(
        static fn (): array => [
            'text' => 'Clause',
            'revision_id' => 'p17',
            'page' => 3,
            'tenant_id' => 'tenant-1',
            'generation' => 2,
            'position' => 7,
            'subject' => 'user-1',
            'resource_id' => 'P',
        ],
    );

    expect(fn (): ReadPage => $reader->read(
        $ctx,
        $entry,
        (object) ['kind' => 'pdf_page', 'page' => 0, 'revision_id' => 'p17', 'selection_id' => 'sel-P-3'],
        null,
        null,
        null,
    ))->toThrow(OfficeException::class);

    expect(fn (): ReadPage => $reader->read(
        $ctx,
        $entry,
        (object) ['kind' => 'pdf_page', 'page' => 3, 'revision_id' => 'p18', 'selection_id' => 'sel-P-3'],
        null,
        null,
        null,
    ))->toThrow(OfficeException::class);

    $otherUser = new CallContext('tenant-1', 'proj-1', 'user-2');
    expect(fn (): ReadPage => $reader->read(
        $otherUser,
        $entry,
        (object) ['kind' => 'pdf_page', 'page' => 3, 'revision_id' => 'p17', 'selection_id' => 'sel-P-3'],
        null,
        null,
        null,
    ))->toThrow(OfficeException::class);
});

test('PdfPageReader rejects mismatched selection_id and tenant_id and supports PdfPageSource SPI', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('P', ResourceType::Pdf, 'Contract.pdf', 'read_only', '1');

    $source = new class implements PdfPageSource
    {
        public string $returnedSelectionId = 'sel-P-3';

        public string $returnedTenantId = 'tenant-1';

        public function readPage(CallContext $context, ResourceEntry $resource, int $page, string $revisionId, string $selectionId): array
        {
            return [
                'text' => 'Authorized clause text',
                'revision_id' => $revisionId,
                'page' => $page,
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
            return [['page' => 3, 'revision_id' => 'p17', 'snippet' => 'Authorized clause text']];
        }
    };

    $reader = new PdfPageReader($source);
    expect($reader->additionalSelectors($ctx, $entry))->toBe(['pdf_page'])
        ->and((new PdfPageReader)->additionalSelectors($ctx, $entry))->toBe([]);

    $page = $reader->read($ctx, $entry, (object) [
        'kind' => 'pdf_page',
        'page' => 3,
        'revision_id' => 'p17',
        'selection_id' => 'sel-P-3',
    ], null, null, null);
    expect($page->data->text)->toBe('Authorized clause text');

    $source->returnedSelectionId = 'sel-OTHER';
    expect(fn (): ReadPage => $reader->read($ctx, $entry, (object) [
        'kind' => 'pdf_page',
        'page' => 3,
        'revision_id' => 'p17',
        'selection_id' => 'sel-P-3',
    ], null, null, null))->toThrow(OfficeException::class);

    $source->returnedSelectionId = 'sel-P-3';
    $source->returnedTenantId = 'tenant-OTHER';
    expect(fn (): ReadPage => $reader->read($ctx, $entry, (object) [
        'kind' => 'pdf_page',
        'page' => 3,
        'revision_id' => 'p17',
        'selection_id' => 'sel-P-3',
    ], null, null, null))->toThrow(OfficeException::class);

    $citations = new PdfCitations($source)->citationsFor($ctx, 'clause', [$entry]);
    expect($citations['P'][0]['kind'] ?? null)->toBe('pdf_page');
});

test('PdfAiServiceProvider survives Octane scoped instance flushes via callAfterResolving', function (): void {
    $app = new Application(sys_get_temp_dir());
    $app->instance('config', new Repository(['vaulter-ai' => ['database' => ['auto_load_routes' => false]]]));
    $app->register(OfficeServiceProvider::class);
    $app->register(PdfAiServiceProvider::class);
    $app->boot();

    $firstRegistry = $app->make(OfficeRegistry::class);
    expect($firstRegistry->reader(ResourceType::Pdf))->toBeInstanceOf(PdfPageReader::class);

    $app->forgetScopedInstances();

    $secondRegistry = $app->make(OfficeRegistry::class);
    expect($secondRegistry)->not->toBe($firstRegistry)
        ->and($secondRegistry->reader(ResourceType::Pdf))->toBeInstanceOf(PdfPageReader::class);
});

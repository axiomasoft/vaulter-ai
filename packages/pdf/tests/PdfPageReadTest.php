<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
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
        ->and($result->data->text)->toBe('Authorized clause text on page 3.')
        ->and($result->data->text)->not->toContain($adjacentSentinel)
        ->and($result->data->loss_report_ref)->toBe('loss-pdf-1')
        ->and($result->truncated)->toBeFalse();
});

test('PdfPageReader rejects page 0, mismatched revision_id, and mismatched subject', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('P', ResourceType::Pdf, 'Contract.pdf', 'read_only', '1');

    $reader = new PdfPageReader(
        static fn (): array => [
            'text' => 'Clause',
            'revision_id' => 'p17',
            'page' => 3,
            'subject' => 'user-1',
            'resource_id' => 'P',
        ],
    );

    expect(fn () => $reader->read(
        $ctx,
        $entry,
        (object) ['kind' => 'pdf_page', 'page' => 0, 'revision_id' => 'p17', 'selection_id' => 'sel-P-3'],
        null,
        null,
        null,
    ))->toThrow(OfficeException::class);

    expect(fn () => $reader->read(
        $ctx,
        $entry,
        (object) ['kind' => 'pdf_page', 'page' => 3, 'revision_id' => 'p18', 'selection_id' => 'sel-P-3'],
        null,
        null,
        null,
    ))->toThrow(OfficeException::class);

    $otherUser = new CallContext('tenant-1', 'proj-1', 'user-2');
    expect(fn () => $reader->read(
        $otherUser,
        $entry,
        (object) ['kind' => 'pdf_page', 'page' => 3, 'revision_id' => 'p17', 'selection_id' => 'sel-P-3'],
        null,
        null,
        null,
    ))->toThrow(OfficeException::class);
});

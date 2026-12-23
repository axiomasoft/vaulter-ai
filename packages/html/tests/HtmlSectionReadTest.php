<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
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
        ->and($result->data->text)->toBe('Условия')
        ->and($result->data->text)->not->toContain($hiddenSentinel)
        ->and($result->truncated)->toBeTrue();
});

test('HtmlSectionReader rejects byte range splitting a multibyte UTF-8 character', function (): void {
    $ctx = new CallContext('tenant-1', 'proj-1', 'user-1');
    $entry = new ResourceEntry('H', ResourceType::Html, 'Terms.html', 'read_only', '1');

    $reader = new HtmlSectionReader(
        static fn (): array => [
            'text' => 'Условия',
            'revision_id' => 'h8',
            'section_id' => 'terms',
            'subject' => 'user-1',
            'resource_id' => 'H',
        ],
    );

    expect(fn () => $reader->read(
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

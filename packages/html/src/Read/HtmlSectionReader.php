<?php

declare(strict_types=1);

namespace Vaulter\Ai\Html\Read;

use Closure;
use stdClass;
use Vaulter\Ai\Core\Contracts\ListsAdditionalReadSelectors;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Html\Contracts\HtmlSectionSource;

/**
 * Optional read-only ResourceReader for authorized HTML section selections.
 * Enforces section_id, revision_id, selection_id, tenant_id scope binding and strict UTF-8 byte
 * half-open range [byte_start, byte_end) slicing — rejecting any cut inside a multi-byte UTF-8 character.
 */
final readonly class HtmlSectionReader implements ListsAdditionalReadSelectors, ResourceReader
{
    /**
     * @param  HtmlSectionSource|(Closure(CallContext, ResourceEntry, string, string, string): ?array{
     *     text?: string,
     *     revision_id?: string,
     *     section_id?: string,
     *     selection_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     resource_id?: string,
     *     truncated?: bool,
     *     loss_report_ref?: ?string,
     *     generation?: int,
     *     position?: int,
     *     boundaries_reliable?: bool
     * })|null  $selectionResolver
     */
    public function __construct(
        private HtmlSectionSource|Closure|null $selectionResolver = null,
    ) {}

    public function resourceType(): ResourceType
    {
        return ResourceType::Html;
    }

    /**
     * @return list<string>
     */
    public function additionalSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        return $this->selectionResolver !== null ? ['html_section'] : [];
    }

    public function read(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
        ?string $afterReceipt,
    ): ReadPage {
        if ($cursor !== null) {
            throw OfficeException::invalidInput('html_section does not support cursor pagination.');
        }

        $extraKeys = array_diff(
            array_keys(get_object_vars($selector)),
            ['kind', 'section_id', 'revision_id', 'selection_id', 'byte_start', 'byte_end'],
        );
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in html_section selector.');
        }

        $kind = $selector->kind ?? null;
        $sectionId = $selector->section_id ?? null;
        $revisionId = $selector->revision_id ?? null;
        $selectionId = $selector->selection_id ?? null;

        if ($kind !== 'html_section') {
            throw OfficeException::invalidInput('HtmlSectionReader only accepts html_section selectors.');
        }
        if (! is_string($sectionId) || $sectionId === '' || strlen($sectionId) > 255) {
            throw OfficeException::invalidInput('html_section.section_id must be a non-empty string.');
        }
        if (! is_string($revisionId) || $revisionId === '' || strlen($revisionId) > 255) {
            throw OfficeException::invalidInput('html_section.revision_id must be a non-empty string.');
        }
        if (! is_string($selectionId) || $selectionId === '' || strlen($selectionId) > 255) {
            throw OfficeException::invalidInput('html_section.selection_id must be a non-empty string.');
        }

        $byteStart = property_exists($selector, 'byte_start') ? $selector->byte_start : null;
        $byteEnd = property_exists($selector, 'byte_end') ? $selector->byte_end : null;
        if (($byteStart !== null && (! is_int($byteStart) || $byteStart < 0))
            || ($byteEnd !== null && (! is_int($byteEnd) || $byteEnd < 0))
            || ($byteStart !== null && $byteEnd !== null && $byteEnd < $byteStart)) {
            throw OfficeException::invalidInput('html_section byte range must satisfy 0 <= byte_start <= byte_end.');
        }

        if ($this->selectionResolver === null) {
            throw OfficeException::unsupportedContent('No HTML selection resolver is configured.');
        }

        $resolved = $this->selectionResolver instanceof HtmlSectionSource
            ? $this->selectionResolver->readSection($context, $resource, $sectionId, $revisionId, $selectionId)
            : ($this->selectionResolver)($context, $resource, $sectionId, $revisionId, $selectionId);
        if ($resolved === null || ! isset($resolved['resource_id'], $resolved['subject'], $resolved['revision_id'], $resolved['text'], $resolved['section_id'])) {
            throw OfficeException::resourceUnavailable();
        }

        if (
            $resolved['resource_id'] !== $resource->resourceId
            || $resolved['subject'] !== $context->effectiveSubject
            || $resolved['section_id'] !== $sectionId
            || $resolved['revision_id'] !== $revisionId
            || (array_key_exists('selection_id', $resolved) && $resolved['selection_id'] !== $selectionId)
            || (array_key_exists('tenant_id', $resolved) && $resolved['tenant_id'] !== $context->tenantId)
        ) {
            throw OfficeException::resourceUnavailable();
        }

        if (($resolved['boundaries_reliable'] ?? true) === false) {
            throw OfficeException::unsupportedContent('HTML selection boundaries are not reliable.');
        }

        $fullText = $resolved['text'];
        $truncated = $resolved['truncated'] ?? false;
        $totalBytes = strlen($fullText);

        if ($byteStart !== null || $byteEnd !== null) {
            $start = $byteStart ?? 0;
            $end = $byteEnd ?? $totalBytes;
            $text = self::sliceUtf8Bytes($fullText, $start, $end);
            $truncated = $truncated || $start > 0 || $end < $totalBytes;
        } else {
            $start = 0;
            $end = $totalBytes;
            $text = $fullText;
        }

        $lossReportRef = $resolved['loss_report_ref'] ?? null;
        $generation = $resolved['generation'] ?? 1;
        $position = $resolved['position'] ?? 1;

        $marker = new Marker($generation, $position);

        $data = (object) [
            'kind' => 'html_section',
            'section_id' => $sectionId,
            'revision_id' => $revisionId,
            'selection_id' => $selectionId,
            'text' => $text,
            'byte_start' => $start,
            'byte_end' => $end,
            'truncated' => $truncated,
            'loss_report_ref' => $lossReportRef,
        ];

        return new ReadPage(
            marker: $marker,
            data: $data,
            truncated: $truncated,
            nextCursor: null,
            selectorKind: 'html_section',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $truncated,
            selectorDependencies: [
                'section_id' => $sectionId,
                'revision_id' => $revisionId,
                'selection_id' => $selectionId,
                'byte_start' => $start,
                'byte_end' => $end,
            ],
        );
    }

    /**
     * Slice UTF-8 text on a half-open byte range [start, end), rejecting any boundary
     * that falls inside a multibyte UTF-8 sequence.
     */
    public static function sliceUtf8Bytes(string $text, int $start, int $end): string
    {
        $len = strlen($text);
        if ($start < 0 || $end < $start || $end > $len) {
            throw OfficeException::invalidInput('html_section byte range is out of bounds.');
        }

        if ($start > 0 && $start < $len && self::isUtf8ContinuationByte(ord($text[$start]))) {
            throw OfficeException::invalidInput('html_section byte_start splits a UTF-8 character.');
        }
        if ($end > 0 && $end < $len && self::isUtf8ContinuationByte(ord($text[$end]))) {
            throw OfficeException::invalidInput('html_section byte_end splits a UTF-8 character.');
        }

        $slice = substr($text, $start, $end - $start);
        if (! mb_check_encoding($slice, 'UTF-8')) {
            throw OfficeException::invalidInput('html_section byte slice is not valid UTF-8.');
        }

        return $slice;
    }

    private static function isUtf8ContinuationByte(int $byte): bool
    {
        return ($byte & 0xC0) === 0x80;
    }
}

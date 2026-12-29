<?php

declare(strict_types=1);

namespace Vaulter\Ai\Pdf\Read;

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
use Vaulter\Ai\Pdf\Contracts\PdfPageSource;

/**
 * Optional read-only ResourceReader for authorized PDF page selections.
 * Enforces page >= 1, revision_id, selection_id, tenant_id scope binding
 * (resource, tenant, subject, page, revision, selection), and never triggers external OCR on empty text pages.
 */
final readonly class PdfPageReader implements ListsAdditionalReadSelectors, ResourceReader
{
    /**
     * @param  PdfPageSource|(Closure(CallContext, ResourceEntry, int, string, string): ?array{
     *     text?: string,
     *     revision_id?: string,
     *     page?: int,
     *     selection_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     resource_id?: string,
     *     truncated?: bool,
     *     loss_report_ref?: ?string,
     *     generation?: int,
     *     position?: int,
     *     geometry_reliable?: bool
     * })|null  $selectionResolver
     */
    public function __construct(
        private PdfPageSource|Closure|null $selectionResolver = null,
    ) {}

    public function resourceType(): ResourceType
    {
        return ResourceType::Pdf;
    }

    /**
     * @return list<string>
     */
    public function additionalSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        return $this->selectionResolver !== null ? ['pdf_page'] : [];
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
            throw OfficeException::invalidInput('pdf_page does not support cursor pagination.');
        }

        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'page', 'revision_id', 'selection_id']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in pdf_page selector.');
        }

        $kind = $selector->kind ?? null;
        $page = $selector->page ?? null;
        $revisionId = $selector->revision_id ?? null;
        $selectionId = $selector->selection_id ?? null;

        if ($kind !== 'pdf_page') {
            throw OfficeException::invalidInput('PdfPageReader only accepts pdf_page selectors.');
        }
        if (! is_int($page) || $page < 1) {
            throw OfficeException::invalidInput('pdf_page.page must be an integer >= 1.');
        }
        if (! is_string($revisionId) || $revisionId === '' || strlen($revisionId) > 255) {
            throw OfficeException::invalidInput('pdf_page.revision_id must be a non-empty string.');
        }
        if (! is_string($selectionId) || $selectionId === '' || strlen($selectionId) > 255) {
            throw OfficeException::invalidInput('pdf_page.selection_id must be a non-empty string.');
        }

        if ($this->selectionResolver === null) {
            throw OfficeException::unsupportedContent('No PDF selection resolver is configured.');
        }

        $resolved = $this->selectionResolver instanceof PdfPageSource
            ? $this->selectionResolver->readPage($context, $resource, $page, $revisionId, $selectionId)
            : ($this->selectionResolver)($context, $resource, $page, $revisionId, $selectionId);
        if ($resolved === null || ! isset($resolved['resource_id'], $resolved['subject'], $resolved['revision_id'], $resolved['text'], $resolved['page'])) {
            throw OfficeException::resourceUnavailable();
        }

        if (
            $resolved['resource_id'] !== $resource->resourceId
            || $resolved['subject'] !== $context->effectiveSubject
            || $resolved['page'] !== $page
            || $resolved['revision_id'] !== $revisionId
            || (array_key_exists('selection_id', $resolved) && $resolved['selection_id'] !== $selectionId)
            || (array_key_exists('tenant_id', $resolved) && $resolved['tenant_id'] !== $context->tenantId)
        ) {
            throw OfficeException::resourceUnavailable();
        }

        if (($resolved['geometry_reliable'] ?? true) === false) {
            throw OfficeException::unsupportedContent('PDF selection geometry is not reliable.');
        }

        $text = $resolved['text'];
        $truncated = $resolved['truncated'] ?? false;
        $lossReportRef = $resolved['loss_report_ref'] ?? null;
        $generation = $resolved['generation'] ?? 1;
        $position = $resolved['position'] ?? 1;

        $marker = new Marker($generation, $position);

        $data = (object) [
            'kind' => 'pdf_page',
            'page' => $page,
            'revision_id' => $revisionId,
            'selection_id' => $selectionId,
            'text' => $text,
            'truncated' => $truncated,
            'loss_report_ref' => $lossReportRef,
        ];

        return new ReadPage(
            marker: $marker,
            data: $data,
            truncated: $truncated,
            nextCursor: null,
            selectorKind: 'pdf_page',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $truncated,
            selectorDependencies: [
                'page' => $page,
                'revision_id' => $revisionId,
                'selection_id' => $selectionId,
            ],
        );
    }
}

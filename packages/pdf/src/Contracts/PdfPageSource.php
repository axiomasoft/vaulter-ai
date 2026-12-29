<?php

declare(strict_types=1);

namespace Vaulter\Ai\Pdf\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Typed SPI implemented by hosts providing authorized PDF page reads and search citations.
 */
interface PdfPageSource
{
    /**
     * Resolve an authorized PDF page selection for the caller.
     *
     * @return array{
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
     * }|null
     */
    public function readPage(
        CallContext $context,
        ResourceEntry $resource,
        int $page,
        string $revisionId,
        string $selectionId,
    ): ?array;

    /**
     * Return search citation matches for an authorized PDF resource.
     *
     * @return list<mixed>
     */
    public function searchCitations(
        CallContext $context,
        ResourceEntry $resource,
        string $query,
    ): array;
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Html\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Typed SPI implemented by hosts providing authorized HTML section reads and search citations.
 */
interface HtmlSectionSource
{
    /**
     * Resolve an authorized HTML section selection for the caller.
     *
     * @return array{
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
     * }|null
     */
    public function readSection(
        CallContext $context,
        ResourceEntry $resource,
        string $sectionId,
        string $revisionId,
        string $selectionId,
    ): ?array;

    /**
     * Return search citation matches for an authorized HTML resource.
     *
     * @return list<mixed>
     */
    public function searchCitations(
        CallContext $context,
        ResourceEntry $resource,
        string $query,
    ): array;
}

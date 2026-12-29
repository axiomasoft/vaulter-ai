<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Typed SPI implemented by hosts providing authorized Slides reads and search citations.
 */
interface SlidesSource
{
    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     generation?: int,
     *     position?: int,
     *     truncated?: bool,
     *     next_cursor?: ?string,
     *     slides: list<array{slide_id: string, index: int, title: string, layout?: string, has_notes?: bool}>
     * }|null
     */
    public function readOutline(
        CallContext $context,
        ResourceEntry $resource,
        ?string $query,
        ?int $limit,
        ?string $cursor,
    ): ?array;

    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     slide_id: string,
     *     index: int,
     *     title: string,
     *     layout?: string,
     *     generation?: int,
     *     position?: int,
     *     shapes: list<array{shape_id: string, type: string, text: string}>
     * }|null
     */
    public function readSlide(
        CallContext $context,
        ResourceEntry $resource,
        string $slideId,
    ): ?array;

    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     slide_id: string,
     *     notes: string,
     *     generation?: int,
     *     position?: int
     * }|null
     */
    public function readNotes(
        CallContext $context,
        ResourceEntry $resource,
        string $slideId,
    ): ?array;

    /**
     * @return list<mixed>
     */
    public function searchCitations(
        CallContext $context,
        ResourceEntry $resource,
        string $query,
    ): array;
}

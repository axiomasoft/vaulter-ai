<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Typed SPI implemented by hosts providing authorized Board reads and search citations.
 */
interface BoardSource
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
     *     node_count: int,
     *     edge_count: int,
     *     frames: list<array{frame_id: string, title: string, node_count: int}>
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
     *     frame_id: string,
     *     title: string,
     *     generation?: int,
     *     position?: int,
     *     nodes: list<array{node_id: string, type: string, label: string, x?: int, y?: int, width?: int, height?: int}>,
     *     edges: list<array{edge_id: string, from_node_id: string, to_node_id: string, label?: string}>
     * }|null
     */
    public function readFrame(
        CallContext $context,
        ResourceEntry $resource,
        string $frameId,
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

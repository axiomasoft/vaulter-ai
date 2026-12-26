<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Typed SPI implemented by hosts providing authorized Cloud folder tree & node metadata reads and citations.
 */
interface CloudSource
{
    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     root_folder_id: string,
     *     generation?: int,
     *     position?: int,
     *     truncated?: bool,
     *     next_cursor?: ?string,
     *     nodes: list<array{
     *         node_id: string,
     *         parent_id?: ?string,
     *         name: string,
     *         kind: string,
     *         mime_type?: ?string,
     *         size_bytes?: int
     *     }>
     * }|null
     */
    public function readFolderTree(
        CallContext $context,
        ResourceEntry $resource,
        ?string $folderId,
        int $depth,
        ?int $limit,
        ?string $cursor,
    ): ?array;

    /**
     * @return array{
     *     resource_id?: string,
     *     tenant_id?: string,
     *     subject?: string,
     *     node_id: string,
     *     parent_id?: ?string,
     *     name: string,
     *     node_kind: string,
     *     mime_type?: ?string,
     *     size_bytes?: int,
     *     updated_at?: ?string,
     *     generation?: int,
     *     position?: int
     * }|null
     */
    public function readNodeMeta(
        CallContext $context,
        ResourceEntry $resource,
        string $nodeId,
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

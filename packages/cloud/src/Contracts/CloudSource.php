<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Hosts provide authorized Cloud reads and citations. Both tree and node reads
 * must include the resource's integer generation and position for the returned
 * snapshot. Advance the marker when nodes change, including renames and moves.
 * SourceScope rejects missing or invalid markers with invalid_input.
 *
 * Include parent_id for every non-root node. To target the tree root, include
 * it in nodes or read its metadata. Supply parent_name only when authorized.
 */
interface CloudSource
{
    /**
     * @return array{
     *     resource_id: string,
     *     tenant_id: string,
     *     subject: string,
     *     root_folder_id: string,
     *     generation: int,
     *     position: int,
     *     truncated?: bool,
     *     next_cursor?: ?string,
     *     nodes: list<array{
     *         node_id: string,
     *         parent_id?: ?string,
     *         name: string,
     *         kind: 'folder'|'file',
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
     *     resource_id: string,
     *     tenant_id: string,
     *     subject: string,
     *     node_id: string,
     *     parent_id?: ?string,
     *     parent_name?: ?string,
     *     name: string,
     *     node_kind: 'folder'|'file',
     *     mime_type?: ?string,
     *     size_bytes?: int,
     *     updated_at?: ?string,
     *     generation: int,
     *     position: int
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

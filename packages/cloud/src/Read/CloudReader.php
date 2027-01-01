<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Read;

use stdClass;
use Vaulter\Ai\Cloud\Contracts\CloudSource;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Read\SourceScope;

/**
 * Authorized ResourceReader for Vaulter Cloud supporting cloud_folder_tree and cloud_node_meta selectors.
 */
final readonly class CloudReader implements ListsReadSelectors, ResourceReader
{
    public function __construct(
        private ?CloudSource $source = null,
    ) {}

    public function resourceType(): ResourceType
    {
        return ResourceType::Cloud;
    }

    /**
     * @return list<string>
     */
    public function baseSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        return $this->source !== null ? ['cloud_folder_tree', 'cloud_node_meta'] : [];
    }

    /**
     * @return array{name: string, kind: 'file'|'folder', parent_id: ?string, parent_name: ?string}
     */
    public static function nodeFromToken(ReadTokenRecord $token, string $nodeId): array
    {
        $deps = $token->dependencies;
        $nodes = $token->selectorKind === 'cloud_folder_tree' && is_array($deps['nodes'] ?? null) ? $deps['nodes'] : [];
        $node = $nodes[$nodeId] ?? null;
        if ($token->selectorKind === 'cloud_node_meta' && ($deps['node_id'] ?? null) === $nodeId) {
            $node = $deps;
            $node['kind'] = $deps['node_kind'] ?? null;
        }

        if (! $token->completeScope || ! is_array($node)
            || ! is_string($node['name'] ?? null) || trim($node['name']) === ''
            || ! in_array($node['kind'] ?? null, ['file', 'folder'], true)
            || ! array_key_exists('parent_id', $node) || ($node['parent_id'] !== null && ! is_string($node['parent_id']))) {
            throw OfficeException::preconditionFailed('Read the named target via cloud_node_meta or a complete cloud_folder_tree first.');
        }

        $parent = $node['parent_id'] !== null ? ($nodes[$node['parent_id']] ?? null) : null;
        $parentName = is_array($parent) ? ($parent['name'] ?? null) : ($node['parent_name'] ?? null);

        return [
            'name' => $node['name'],
            'kind' => $node['kind'],
            'parent_id' => $node['parent_id'],
            'parent_name' => is_string($parentName) && trim($parentName) !== '' ? $parentName : null,
        ];
    }

    public function read(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
        ?string $afterReceipt,
    ): ReadPage {
        $kind = $selector->kind ?? null;
        if (! is_string($kind)) {
            throw OfficeException::invalidInput('CloudReader requires a string selector.kind.');
        }

        if ($this->source === null) {
            throw OfficeException::unsupportedContent('No CloudSource is configured.');
        }

        return match ($kind) {
            'cloud_folder_tree' => $this->readFolderTree($context, $resource, $selector, $limit, $cursor),
            'cloud_node_meta' => $this->readNodeMeta($context, $resource, $selector, $cursor),
            default => throw OfficeException::invalidInput('CloudReader only accepts cloud_folder_tree or cloud_node_meta selectors.'),
        };
    }

    private function readFolderTree(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
    ): ReadPage {
        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'folder_id', 'depth']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in cloud_folder_tree selector.');
        }

        $folderId = property_exists($selector, 'folder_id') ? $selector->folder_id : null;
        if ($folderId !== null && (! is_string($folderId) || $folderId === '' || strlen($folderId) > 255)) {
            throw OfficeException::invalidInput('cloud_folder_tree.folder_id must be a non-empty string.');
        }

        $depth = property_exists($selector, 'depth') ? $selector->depth : 1;
        if (! is_int($depth) || $depth < 1 || $depth > 5) {
            throw OfficeException::invalidInput('cloud_folder_tree.depth must be an integer between 1 and 5.');
        }

        $resolved = $this->source?->readFolderTree($context, $resource, $folderId, $depth, $limit, $cursor);
        if ($resolved === null) {
            throw OfficeException::resourceUnavailable();
        }
        $marker = SourceScope::assert($resolved, $context, $resource);

        $nodes = [];
        $nodeDetails = [];
        foreach ($resolved['nodes'] as $node) {
            $item = [
                'node_id' => $node['node_id'],
                'name' => $node['name'],
                'kind' => $node['kind'],
            ];
            if (array_key_exists('parent_id', $node)) {
                $item['parent_id'] = $node['parent_id'];
            }
            if (array_key_exists('mime_type', $node)) {
                $item['mime_type'] = $node['mime_type'];
            }
            if (isset($node['size_bytes'])) {
                $item['size_bytes'] = $node['size_bytes'];
            }
            $nodes[] = (object) $item;
            $nodeDetails[$node['node_id']] = [
                'name' => $node['name'],
                'kind' => $node['kind'],
                'parent_id' => $node['parent_id'] ?? null,
            ];
        }

        $truncated = $resolved['truncated'] ?? false;
        $nextCursor = $truncated && is_string($resolved['next_cursor'] ?? null) && $resolved['next_cursor'] !== ''
            ? $resolved['next_cursor']
            : null;

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'cloud_folder_tree',
                'root_folder_id' => $resolved['root_folder_id'],
                'nodes' => $nodes,
            ],
            truncated: $truncated,
            nextCursor: $nextCursor,
            selectorKind: 'cloud_folder_tree',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $truncated,
            selectorDependencies: [
                'root_folder_id' => $resolved['root_folder_id'],
                'nodes' => $nodeDetails,
            ],
        );
    }

    private function readNodeMeta(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?string $cursor,
    ): ReadPage {
        if ($cursor !== null) {
            throw OfficeException::invalidInput('cloud_node_meta does not support cursor pagination.');
        }

        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'node_id']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in cloud_node_meta selector.');
        }

        $nodeId = $selector->node_id ?? null;
        if (! is_string($nodeId) || $nodeId === '' || strlen($nodeId) > 255) {
            throw OfficeException::invalidInput('cloud_node_meta.node_id must be a non-empty string.');
        }

        $resolved = $this->source?->readNodeMeta($context, $resource, $nodeId);
        if ($resolved === null || $resolved['node_id'] !== $nodeId) {
            throw OfficeException::resourceUnavailable();
        }
        $marker = SourceScope::assert($resolved, $context, $resource);

        $data = [
            'kind' => 'cloud_node_meta',
            'node_id' => $nodeId,
            'name' => $resolved['name'],
            'node_kind' => $resolved['node_kind'],
        ];
        if (array_key_exists('parent_id', $resolved)) {
            $data['parent_id'] = $resolved['parent_id'];
        }
        if (array_key_exists('mime_type', $resolved)) {
            $data['mime_type'] = $resolved['mime_type'];
        }
        if (isset($resolved['size_bytes'])) {
            $data['size_bytes'] = $resolved['size_bytes'];
        }
        if (array_key_exists('updated_at', $resolved)) {
            $data['updated_at'] = $resolved['updated_at'];
        }

        return new ReadPage(
            marker: $marker,
            data: (object) $data,
            truncated: false,
            nextCursor: null,
            selectorKind: 'cloud_node_meta',
            schemaRevision: $resource->schemaRevision,
            completeScope: true,
            selectorDependencies: [
                'node_id' => $nodeId,
                'name' => $resolved['name'],
                'node_kind' => $resolved['node_kind'],
                'parent_id' => $resolved['parent_id'] ?? null,
                'parent_name' => $resolved['parent_name'] ?? null,
            ],
        );
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Read;

use stdClass;
use Vaulter\Ai\Board\Contracts\BoardSource;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/**
 * Authorized ResourceReader for Vaulter boards supporting board_outline and board_frame selectors.
 */
final readonly class BoardReader implements ListsReadSelectors, ResourceReader
{
    public function __construct(
        private ?BoardSource $source = null,
    ) {}

    public function resourceType(): ResourceType
    {
        return ResourceType::Board;
    }

    /**
     * @return list<string>
     */
    public function baseSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        return $this->source !== null ? ['board_outline', 'board_frame'] : [];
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
            throw OfficeException::invalidInput('BoardReader requires a string selector.kind.');
        }

        if ($this->source === null) {
            throw OfficeException::unsupportedContent('No BoardSource is configured.');
        }

        return match ($kind) {
            'board_outline' => $this->readOutline($context, $resource, $selector, $limit, $cursor),
            'board_frame' => $this->readFrame($context, $resource, $selector, $cursor),
            default => throw OfficeException::invalidInput('BoardReader only accepts board_outline or board_frame selectors.'),
        };
    }

    private function readOutline(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
    ): ReadPage {
        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'query']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in board_outline selector.');
        }

        $query = property_exists($selector, 'query') ? $selector->query : null;
        if ($query !== null && (! is_string($query) || strlen($query) > 512 || ! mb_check_encoding($query, 'UTF-8'))) {
            throw OfficeException::invalidInput('board_outline.query must be valid UTF-8 up to 512 bytes.');
        }

        $resolved = $this->source?->readOutline($context, $resource, $query, $limit, $cursor);
        if ($resolved === null) {
            throw OfficeException::resourceUnavailable();
        }
        $this->assertScope($resolved, $context, $resource);

        $frames = [];
        foreach ($resolved['frames'] as $frame) {
            $frames[] = (object) [
                'frame_id' => $frame['frame_id'],
                'title' => $frame['title'],
                'node_count' => $frame['node_count'],
            ];
        }

        $truncated = $resolved['truncated'] ?? false;
        $nextCursor = $truncated && is_string($resolved['next_cursor'] ?? null) && $resolved['next_cursor'] !== ''
            ? $resolved['next_cursor']
            : null;
        $marker = new Marker($resolved['generation'] ?? 1, $resolved['position'] ?? 1);

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'board_outline',
                'frames' => $frames,
                'node_count' => $resolved['node_count'],
                'edge_count' => $resolved['edge_count'],
            ],
            truncated: $truncated,
            nextCursor: $nextCursor,
            selectorKind: 'board_outline',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $truncated && $query === null,
            selectorDependencies: ['query' => $query],
        );
    }

    private function readFrame(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?string $cursor,
    ): ReadPage {
        if ($cursor !== null) {
            throw OfficeException::invalidInput('board_frame does not support cursor pagination.');
        }

        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'frame_id']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in board_frame selector.');
        }

        $frameId = $selector->frame_id ?? null;
        if (! is_string($frameId) || $frameId === '' || strlen($frameId) > 255) {
            throw OfficeException::invalidInput('board_frame.frame_id must be a non-empty string.');
        }

        $resolved = $this->source?->readFrame($context, $resource, $frameId);
        if ($resolved === null || $resolved['frame_id'] !== $frameId) {
            throw OfficeException::resourceUnavailable();
        }
        $this->assertScope($resolved, $context, $resource);

        $nodes = [];
        $nodeIds = [];
        foreach ($resolved['nodes'] as $node) {
            $item = [
                'node_id' => $node['node_id'],
                'type' => $node['type'],
                'label' => $node['label'],
            ];
            foreach (['x', 'y', 'width', 'height'] as $coord) {
                if (isset($node[$coord])) {
                    $item[$coord] = $node[$coord];
                }
            }
            $nodes[] = (object) $item;
            $nodeIds[] = $node['node_id'];
        }

        $edges = [];
        foreach ($resolved['edges'] as $edge) {
            $item = [
                'edge_id' => $edge['edge_id'],
                'from_node_id' => $edge['from_node_id'],
                'to_node_id' => $edge['to_node_id'],
            ];
            if (isset($edge['label']) && $edge['label'] !== '') {
                $item['label'] = $edge['label'];
            }
            $edges[] = (object) $item;
        }

        $marker = new Marker($resolved['generation'] ?? 1, $resolved['position'] ?? 1);

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'board_frame',
                'frame_id' => $frameId,
                'title' => $resolved['title'],
                'nodes' => $nodes,
                'edges' => $edges,
            ],
            truncated: false,
            nextCursor: null,
            selectorKind: 'board_frame',
            schemaRevision: $resource->schemaRevision,
            completeScope: true,
            selectorDependencies: [
                'frame_id' => $frameId,
                'node_ids' => $nodeIds,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $resolved
     */
    private function assertScope(array $resolved, CallContext $context, ResourceEntry $resource): void
    {
        if (array_key_exists('resource_id', $resolved) && $resolved['resource_id'] !== $resource->resourceId) {
            throw OfficeException::resourceUnavailable();
        }
        if (array_key_exists('tenant_id', $resolved) && $resolved['tenant_id'] !== $context->tenantId) {
            throw OfficeException::resourceUnavailable();
        }
        if (array_key_exists('subject', $resolved) && $resolved['subject'] !== $context->effectiveSubject) {
            throw OfficeException::resourceUnavailable();
        }
    }
}

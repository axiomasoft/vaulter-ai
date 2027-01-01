<?php

declare(strict_types=1);

namespace Vaulter\Ai\Drive;

use Closure;
use Generator;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Throwable;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\SearchOptions;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Vaulter;

/** @internal Shared Drive access checks for the Documents and Sheets adapters. */
final readonly class DriveResourceResolver
{
    /**
     * @param  Closure(CallContext, DriveHandle): bool  $matchesScope
     * @param  Closure(NodeSnapshot): ?ResourceEntry  $toEntry
     */
    public function __construct(
        private Vaulter $vaulter,
        private Closure $matchesScope,
        private Closure $toEntry,
        private bool $scanLargeViewBatches,
    ) {}

    /**
     * Projection keys use integers for bigint hosts. Standalone Sheets compares the exact tenant strings.
     *
     * @return ($preserveString is true ? string : int|string)
     */
    public static function normalizeTenantKey(IdsOptions $ids, string $raw, bool $preserveString = false): int|string
    {
        if ($ids->hostKeys !== 'bigint') {
            return $raw;
        }
        if (preg_match('/^[0-9]+$/', $raw) !== 1) {
            throw OfficeException::resourceUnavailable();
        }

        return $preserveString ? $raw : (int) $raw;
    }

    public function findAccessible(CallContext $context, Authorizable $actor, string $resourceId, string $permission): ?ResourceEntry
    {
        return $this->findIn($this->candidateDrives($context, $actor), $actor, $resourceId, $permission);
    }

    /**
     * @param  list<string>  $resourceIds
     * @return array<string, ResourceEntry>
     */
    public function filterAccessible(CallContext $context, Authorizable $actor, array $resourceIds, string $permission): array
    {
        // Resolve the caller's drives once for the whole batch, not once per id.
        $drives = $this->candidateDrives($context, $actor);
        if ($this->scanLargeViewBatches && $permission === Ability::View->value && count($resourceIds) > 8) {
            return $this->batchFindViewAccessible($drives, $actor, $resourceIds);
        }

        $result = [];
        foreach ($resourceIds as $resourceId) {
            $entry = $this->findIn($drives, $actor, $resourceId, $permission);
            if ($entry !== null) {
                $result[$resourceId] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param  list<DriveHandle>  $drives
     * @param  list<string>  $resourceIds
     * @return array<string, ResourceEntry>
     */
    private function batchFindViewAccessible(array $drives, Authorizable $actor, array $resourceIds): array
    {
        $pending = array_flip($resourceIds);
        $matchedById = [];

        foreach ($drives as $drive) {
            $acting = $drive->actingAs($actor);
            $cursor = null;
            do {
                try {
                    $page = $acting->nodes()->search(
                        '',
                        SearchOptions::make()->perPage(200)->cursor($cursor),
                    );
                } catch (Throwable) {
                    break;
                }

                foreach ($page->items as $node) {
                    /** @var NodeSnapshot $node */
                    if (! isset($pending[$node->id])) {
                        continue;
                    }
                    $entry = ($this->toEntry)($node);
                    unset($pending[$node->id]);
                    if ($entry !== null) {
                        $matchedById[$entry->resourceId] = $entry;
                    }
                    if ($pending === []) {
                        break 2;
                    }
                }
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
        }

        $ordered = [];
        foreach ($resourceIds as $resourceId) {
            if (isset($matchedById[$resourceId])) {
                $ordered[$resourceId] = $matchedById[$resourceId];
            }
        }

        return $ordered;
    }

    /** @param  list<DriveHandle>  $drives */
    private function findIn(array $drives, Authorizable $actor, string $resourceId, string $permission): ?ResourceEntry
    {
        foreach ($drives as $drive) {
            $acting = $drive->actingAs($actor);

            $node = self::findAuthorizedNode($acting, $resourceId);
            if ($node === null) {
                continue;
            }

            $entry = ($this->toEntry)($node);
            if ($entry === null) {
                return null;
            }

            if ($permission !== Ability::View->value) {
                $abilities = $acting->nodes()->abilities($node);
                if (! ($abilities->flags[$permission] ?? false)) {
                    return null;
                }
            }

            return $entry;
        }

        return null;
    }

    /**
     * @return list<DriveHandle>
     */
    public function candidateDrives(CallContext $context, Authorizable $actor): array
    {
        if ($context->driveId !== null && $context->driveId !== '') {
            $drive = $this->vaulter->findDriveById($context->driveId);
            if ($drive === null || ! ($this->matchesScope)($context, $drive)) {
                return [];
            }

            return [$drive];
        }

        $drives = [];
        $cursor = null;
        do {
            $page = $this->vaulter->drives($actor, ListOptions::make()->perPage(50)->cursor($cursor));
            foreach ($page->items as $snapshot) {
                $handle = $this->vaulter->findDriveById($snapshot->id);
                if ($handle !== null && ($this->matchesScope)($context, $handle)) {
                    $drives[] = $handle;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $drives;
    }

    public static function findAuthorizedNode(DriveHandle $acting, string $nodeId): ?NodeSnapshot
    {
        try {
            return $acting->nodes()->find($nodeId);
        } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException) {
            return null;
        }
    }

    /**
     * @return Generator<int, NodeSnapshot>
     */
    public static function visibleDocuments(DriveHandle $actingDrive): Generator
    {
        $queue = [null];
        while ($queue !== []) {
            $folderId = array_shift($queue);
            $cursor = null;
            do {
                try {
                    $page = $actingDrive->nodes()->children(
                        $folderId,
                        ListOptions::make()->perPage(100)->cursor($cursor),
                    );
                } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException) {
                    break;
                }
                foreach ($page->items as $node) {
                    /** @var NodeSnapshot $node */
                    if ($node->kind === NodeKind::Folder) {
                        $queue[] = $node->id;

                        continue;
                    }
                    if ($node->kind === NodeKind::Document && $node->document !== null) {
                        yield $node;
                    }
                }
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
        }
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Override;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;

/**
 * Aggregates multiple ResourceDirectory implementations across Office domains
 * (e.g. Drive documents/sheets, Mail mailboxes, Cloud folders, Slides, Boards).
 * Preserves first-directory precedence per resource_id and short-circuits batch lookups.
 */
final readonly class CompositeResourceDirectory implements ResourceDirectory
{
    /** @var list<ResourceDirectory> */
    private array $directories;

    /**
     * @param  iterable<ResourceDirectory>  $directories
     */
    public function __construct(iterable $directories = [])
    {
        $list = [];
        foreach ($directories as $directory) {
            if ($directory === $this) {
                continue;
            }
            $list[] = $directory;
        }
        $this->directories = $list;
    }

    public function with(ResourceDirectory ...$directories): self
    {
        return new self([...$this->directories, ...$directories]);
    }

    /**
     * @return list<ResourceDirectory>
     */
    public function directories(): array
    {
        return $this->directories;
    }

    /**
     * @return list<ResourceEntry>
     */
    #[Override]
    public function searchCandidates(
        CallContext $context,
        string $query,
        ?ResourceType $resourceType,
        int $maxCandidates,
    ): array {
        if ($this->directories === [] || $maxCandidates < 1) {
            return [];
        }

        /** @var array<string, ResourceEntry> $seen */
        $seen = [];
        foreach ($this->directories as $directory) {
            $remaining = $maxCandidates - count($seen);
            if ($remaining <= 0) {
                break;
            }

            $batch = $directory->searchCandidates($context, $query, $resourceType, $remaining);
            foreach ($batch as $entry) {
                if (! isset($seen[$entry->resourceId])) {
                    $seen[$entry->resourceId] = $entry;
                    if (count($seen) >= $maxCandidates) {
                        break 2;
                    }
                }
            }
        }

        return array_values($seen);
    }

    #[Override]
    public function findAccessible(
        CallContext $context,
        string $resourceId,
        string $permission = 'view',
    ): ?ResourceEntry {
        foreach ($this->directories as $directory) {
            $entry = $directory->findAccessible($context, $resourceId, $permission);
            if ($entry !== null) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $resourceIds
     * @return array<string, ResourceEntry>
     */
    #[Override]
    public function filterAccessible(
        CallContext $context,
        array $resourceIds,
        string $permission = 'view',
    ): array {
        if ($this->directories === [] || $resourceIds === []) {
            return [];
        }

        $remaining = array_values(array_unique($resourceIds));
        /** @var array<string, ResourceEntry> $accessible */
        $accessible = [];

        foreach ($this->directories as $directory) {
            if ($remaining === []) {
                break;
            }

            $found = $directory->filterAccessible($context, $remaining, $permission);
            if ($found === []) {
                continue;
            }

            $stillMissing = [];
            foreach ($remaining as $id) {
                if (isset($found[$id])) {
                    $accessible[$id] = $found[$id];
                } else {
                    $stillMissing[] = $id;
                }
            }
            $remaining = $stillMissing;
        }

        return $accessible;
    }
}

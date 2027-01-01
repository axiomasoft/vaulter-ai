<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Override;
use Vaulter\Ai\Core\Contracts\PublicationDirectory;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;

/**
 * Aggregates multiple ResourceDirectory implementations across Office domains
 * (e.g. Drive documents/sheets, Mail mailboxes, Cloud folders, Slides, Boards).
 * Preserves first-directory precedence per resource_id and short-circuits batch lookups.
 */
final readonly class CompositeResourceDirectory implements PublicationDirectory
{
    /** @var list<ResourceDirectory> */
    private array $directories;

    /**
     * @param  iterable<ResourceDirectory>  $directories
     */
    public function __construct(iterable $directories = [], private ?PublicationProfiles $profiles = null)
    {
        $list = [];
        foreach ($directories as $directory) {
            if ($directory === $this || in_array($directory, $list, true)) {
                continue;
            }
            $list[] = $directory;
        }
        $this->directories = $list;
    }

    public function with(ResourceDirectory ...$directories): self
    {
        return new self([...$this->directories, ...$directories], $this->profiles);
    }

    /**
     * @return list<ResourceDirectory>
     */
    public function directories(): array
    {
        return $this->directories;
    }

    #[Override]
    public function supportsPublishedCopies(): bool
    {
        return $this->publicationDirectories() !== [];
    }

    /** @return list<PublicationDirectory> */
    private function publicationDirectories(): array
    {
        $directories = [];
        foreach ($this->directories as $directory) {
            if ($directory instanceof PublicationDirectory && $directory->supportsPublishedCopies()) {
                $directories[] = $directory;
            }
        }

        return $directories;
    }

    /** @return list<ResourceDirectory> */
    private function forContext(CallContext $context): array
    {
        // A missing release must never fall through to a workspace-only directory.
        return $this->profiles?->policy($context->profile) === null
            ? $this->directories
            : $this->publicationDirectories();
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
        foreach ($this->forContext($context) as $directory) {
            // Earlier hits may also be the first matches returned by this member.
            $batch = $directory->searchCandidates($context, $query, $resourceType, $maxCandidates);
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
        foreach ($this->forContext($context) as $directory) {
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
        return $this->filter($context, $resourceIds, $permission, null);
    }

    #[Override]
    public function filterPublished(CallContext $context, array $resourceIds, string $query): array
    {
        return $this->filter($context, $resourceIds, 'view', $query);
    }

    /**
     * @param  list<string>  $resourceIds
     * @return array<string, ResourceEntry>
     */
    private function filter(CallContext $context, array $resourceIds, string $permission, ?string $publishedQuery): array
    {
        $remaining = array_values(array_unique($resourceIds));
        /** @var array<string, ResourceEntry> $accessible */
        $accessible = [];

        $directories = $publishedQuery === null ? $this->forContext($context) : $this->publicationDirectories();
        foreach ($directories as $directory) {
            if ($remaining === []) {
                break;
            }

            $found = $publishedQuery !== null && $directory instanceof PublicationDirectory
                ? $directory->filterPublished($context, $remaining, $publishedQuery)
                : $directory->filterAccessible($context, $remaining, $permission);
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

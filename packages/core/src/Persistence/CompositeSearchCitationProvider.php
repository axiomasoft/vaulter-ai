<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Override;
use Throwable;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Aggregates one or more SearchCitationProvider instances per resource_id.
 * Only emits citations for resource IDs present in the authorized entries list,
 * and isolates individual provider failures so remaining resources keep their citations.
 */
final readonly class CompositeSearchCitationProvider implements SearchCitationProvider
{
    public const int MAX_MATCHES_PER_RESOURCE = 10;

    public const int MAX_SNIPPET_LENGTH = 1024;

    /** @var list<SearchCitationProvider> */
    private array $providers;

    /**
     * @param  iterable<SearchCitationProvider>  $providers
     */
    public function __construct(iterable $providers = [])
    {
        $list = [];
        foreach ($providers as $provider) {
            $list[] = $provider;
        }
        $this->providers = $list;
    }

    /**
     * @param  list<ResourceEntry>  $entries
     * @return array<string, list<array<string, mixed>>>
     */
    #[Override]
    public function citationsFor(CallContext $context, ?string $query, array $entries): array
    {
        if ($this->providers === [] || $entries === []) {
            return [];
        }

        /** @var array<string, true> $allowedIds */
        $allowedIds = [];
        foreach ($entries as $entry) {
            $allowedIds[$entry->resourceId] = true;
        }

        /** @var array<string, list<array<string, mixed>>> $merged */
        $merged = [];
        foreach ($this->providers as $provider) {
            try {
                $batch = $provider->citationsFor($context, $query, $entries);
            } catch (Throwable) {
                continue;
            }

            foreach ($batch as $resourceId => $matches) {
                if (! isset($allowedIds[$resourceId]) || $matches === []) {
                    continue;
                }
                $merged[$resourceId] ??= [];
                foreach ($matches as $match) {
                    if (count($merged[$resourceId]) >= self::MAX_MATCHES_PER_RESOURCE) {
                        break;
                    }
                    if (! is_array($match)) {
                        continue;
                    }
                    if (is_string($match['snippet'] ?? null) && mb_strlen($match['snippet']) > self::MAX_SNIPPET_LENGTH) {
                        $match['snippet'] = mb_substr($match['snippet'], 0, self::MAX_SNIPPET_LENGTH);
                    }
                    $merged[$resourceId][] = $match;
                }
            }
        }

        return $merged;
    }
}

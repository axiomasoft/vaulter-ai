<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Override;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Aggregates one or more SearchCitationProvider instances per resource_id.
 */
final readonly class CompositeSearchCitationProvider implements SearchCitationProvider
{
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

        /** @var array<string, list<array<string, mixed>>> $merged */
        $merged = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->citationsFor($context, $query, $entries) as $resourceId => $matches) {
                if ($matches === []) {
                    continue;
                }
                foreach ($matches as $match) {
                    $merged[$resourceId] ??= [];
                    $merged[$resourceId][] = $match;
                }
            }
        }

        return $merged;
    }
}

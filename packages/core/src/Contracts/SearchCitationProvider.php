<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Supplies normalized block/cell search match citations for returned office.search items
 * when the `search_citations` read selector feature is enabled for the caller profile.
 */
interface SearchCitationProvider
{
    /**
     * @param  list<ResourceEntry>  $entries
     * @return array<string, list<array<string, mixed>>> Keyed by resource_id.
     */
    public function citationsFor(CallContext $context, ?string $query, array $entries): array;
}

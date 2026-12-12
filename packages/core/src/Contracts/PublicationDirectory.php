<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/** Directory supporting revision-bound resources, including fresh matches on cursor pages. */
interface PublicationDirectory extends ResourceDirectory
{
    public function supportsPublishedCopies(): bool;

    /**
     * @param  list<string>  $resourceIds
     * @return array<string, ResourceEntry>
     */
    public function filterPublished(CallContext $context, array $resourceIds, string $query): array;
}

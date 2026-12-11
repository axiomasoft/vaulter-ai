<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Policy deciding whether a resource in a given publication state (`'draft'` or `'published'`)
 * is visible in office search and read operations for the caller.
 */
interface PublicationVisibilityPolicy
{
    public function allows(CallContext $context, ResourceEntry $resource, string $publicationState): bool;
}

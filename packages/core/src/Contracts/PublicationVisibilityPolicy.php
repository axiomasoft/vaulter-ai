<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Decides whether a resource is visible in office search and read operations.
 * Text search reports `unknown` when no projection head establishes `draft` or
 * `published`. Published-only policies must allow only `published`.
 */
interface PublicationVisibilityPolicy
{
    public function allows(CallContext $context, ResourceEntry $resource, string $publicationState): bool;
}

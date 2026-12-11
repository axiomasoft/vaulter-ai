<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Override;
use Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Backward-compatible default visibility policy allowing both draft and published resources.
 */
final readonly class AllowAllPublicationVisibilityPolicy implements PublicationVisibilityPolicy
{
    #[Override]
    public function allows(CallContext $context, ResourceEntry $resource, string $publicationState): bool
    {
        return true;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Optional read-only contract exposed alongside CommandWriteCapability to report a resource's active write mode.
 */
interface ResolvesResourceWriteMode
{
    public function writeMode(CallContext $context, ResourceEntry $resource): ?string;
}

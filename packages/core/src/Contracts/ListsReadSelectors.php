<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Optional contract for ResourceReader implementations that advertise base read
 * selector kinds active whenever the reader is configured for a resource type.
 */
interface ListsReadSelectors
{
    /**
     * @return list<string>
     */
    public function baseSelectors(CallContext $context, ?ResourceEntry $resource = null): array;
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;

/**
 * Optional contract for ResourceReader implementations that expose opt-in read selectors
 * (such as `sheet_range`) gated by host profile and owner support.
 */
interface ListsAdditionalReadSelectors
{
    /**
     * @return list<string>
     */
    public function additionalSelectors(CallContext $context, ?ResourceEntry $resource = null): array;
}

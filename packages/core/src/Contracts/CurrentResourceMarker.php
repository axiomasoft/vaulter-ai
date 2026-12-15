<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ResourceEntry;

/** Authoritative owner position for approval checks, independent of the search index. */
interface CurrentResourceMarker
{
    public function currentMarker(CallContext $context, ResourceEntry $resource): Marker;
}

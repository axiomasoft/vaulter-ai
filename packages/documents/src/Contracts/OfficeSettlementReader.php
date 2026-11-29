<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Contracts;

use Vaulter\Ai\Core\Data\BoundOwnerRoute;
use Vaulter\Ai\Documents\Data\OwnerCommandState;

/** Internal metadata lookup for a persisted Office route, including commands still running. */
interface OfficeSettlementReader
{
    public function lookup(BoundOwnerRoute $route): ?OwnerCommandState;
}

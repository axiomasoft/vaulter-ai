<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Contracts;

use Vaulter\Ai\Core\Data\BoundOwnerRoute;
use Vaulter\Ai\Documents\Data\TerminalSettlement;

/** Internal metadata lookup for a persisted Office route. */
interface OfficeSettlementReader
{
    public function lookup(BoundOwnerRoute $route): ?TerminalSettlement;
}

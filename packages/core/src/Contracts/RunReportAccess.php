<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;

/** Resolve the active assignment on every read. Resource access is checked independently. */
interface RunReportAccess
{
    public function canView(CallContext $viewer, string $runId, string $initiator): bool;
}

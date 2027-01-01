<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Closure;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;

/**
 * Optional capability for hosts sharing Vaulter's database connection.
 * In the tenant transaction, return a recorded outcome first. For a new command,
 * run the guard before writing and propagate any failure to roll back the transaction.
 * The same idempotency and domain checks apply as for commit().
 */
interface GuardedHostCommandExecutor extends HostCommandExecutor
{
    /** @param Closure(): void $assertCanCommit */
    public function commitGuarded(CommandScope $scope, PreparedPlan $plan, Closure $assertCanCommit): CommandOutcome;
}

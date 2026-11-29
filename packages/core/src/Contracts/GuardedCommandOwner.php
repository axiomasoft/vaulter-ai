<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Closure;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;

interface GuardedCommandOwner extends CommandOwner
{
    /** @param Closure(): void $assertCanCommit Run in the transaction that persists the owner command. */
    public function commitGuarded(CommandScope $scope, PreparedPlan $plan, Closure $assertCanCommit): CommandOutcome;
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use stdClass;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;

/**
 * Within a command scope, the same command_id returns the first outcome, including a rejection.
 * Persist the outcome atomically with the mutation and make it available to status()
 * across workers and retries.
 */
interface HostCommandExecutor
{
    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome;

    public function status(CommandScope $scope): CommandOutcome;

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass;
}

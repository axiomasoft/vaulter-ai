<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Contracts;

use stdClass;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;

/**
 * Optional host SPI executing human-approved Board mutations, status queries, and verification.
 */
interface BoardCommandExecutor
{
    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome;

    public function status(CommandScope $scope): CommandOutcome;

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass;
}

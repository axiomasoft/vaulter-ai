<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Contracts;

use stdClass;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;

/**
 * Optional host SPI executing human-approved Slides mutations, status queries, and receipt verification.
 */
interface SlidesCommandExecutor
{
    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome;

    public function status(CommandScope $scope): CommandOutcome;

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass;
}

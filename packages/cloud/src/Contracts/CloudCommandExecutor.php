<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Contracts;

use stdClass;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;

/**
 * Optional host SPI executing human-approved Cloud folder/rename mutations, status, and verification.
 */
interface CloudCommandExecutor
{
    /**
     * The write must be idempotent on CommandScope::commandId. In one transaction,
     * return any recorded outcome or recheck the initiator's node-level permission,
     * the plan's base marker and the target preconditions before applying the write.
     * Persist and return rejected(precondition_failed) on a mismatch.
     *
     * Compare previous_name, node_kind and parent_id for a rename. For creation
     * compare the destination folder's previous_name, node_kind and previous_parent_id
     * because parent_id identifies the destination itself.
     */
    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome;

    public function status(CommandScope $scope): CommandOutcome;

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass;
}

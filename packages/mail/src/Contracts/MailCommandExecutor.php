<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Contracts;

use stdClass;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;

/**
 * Optional host SPI executing human-approved Mail draft creation/reply mutations, status, and verification.
 * Implementations persist drafts only and never transmit outbound mail automatically.
 */
interface MailCommandExecutor
{
    /**
     * For mail.draft_reply@1 persist exactly the resolved_to and resolved_cc
     * lists in the approved plan's preconditions. Never expand reply_all again.
     * Reject a changed source_recipients snapshot at the point of writing.
     */
    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome;

    public function status(CommandScope $scope): CommandOutcome;

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass;
}

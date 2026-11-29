<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ErrorCode;

interface ProposalTargetCompatibility
{
    public function incompatibility(CallContext $initiator, StoredProposal $proposal): ?ErrorCode;
}

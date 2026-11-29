<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\StoredProposal;

/** Owner and projection checks made while holding the proposal lock. */
interface ProposalCommitGuard
{
    public function blocksCommit(StoredProposal $proposal): bool;

    public function hasOwnerCommand(StoredProposal $proposal): bool;
}

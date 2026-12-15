<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\RunDelegation;

interface MeteredRunDelegationStore extends RunDelegationStoreInterface
{
    /** Atomically debit one tool invocation against this exact live delegation. */
    public function consume(RunDelegation $grant): bool;
}

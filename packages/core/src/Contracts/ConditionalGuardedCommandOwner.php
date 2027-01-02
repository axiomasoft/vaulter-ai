<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

/**
 * Guarded command owner whose guarded-commit support depends on its runtime wiring.
 */
interface ConditionalGuardedCommandOwner extends GuardedCommandOwner
{
    public function supportsGuardedCommit(): bool;
}

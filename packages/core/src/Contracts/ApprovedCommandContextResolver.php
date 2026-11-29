<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;

/** Host-authenticated lookup of the proposal initiator's current context for decisions and dispatch. */
interface ApprovedCommandContextResolver
{
    public function resolve(string $tenantId, string $proposalId): ?CallContext;
}

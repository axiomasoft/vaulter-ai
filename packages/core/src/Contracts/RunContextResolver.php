<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;

/**
 * Rebuild the initiator's current host context for this exact run.
 * For a delegated run, set office_run_id and office_delegation_id from trusted
 * host storage. Never derive them or any permissions from prompt or tool JSON.
 */
interface RunContextResolver
{
    public function resolve(string $tenantId, string $runId): ?CallContext;
}

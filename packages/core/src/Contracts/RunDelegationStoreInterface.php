<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\RunDelegation;

/**
 * Host-managed store for short-lived run delegation credentials (`<= 900s` TTL).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RunDelegationStoreInterface
{
    /**
     * @param  array<string, mixed>  $claims
     */
    public function issue(
        string $tenantId,
        string $runId,
        CallContext $initiator,
        int $ttlSeconds = 900,
        array $claims = [],
    ): RunDelegation;

    public function resolve(string $tenantId, string $runId): ?RunDelegation;

    public function revoke(string $tenantId, string $runId): void;
}

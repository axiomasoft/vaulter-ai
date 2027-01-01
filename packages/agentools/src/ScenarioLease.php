<?php

declare(strict_types=1);

namespace Vaulter\Ai\AgenTools;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Persistence\Runs;

/** A scenario may retry, continue or compensate after a tool failure. Lease loss stops all three. */
final class ScenarioLease
{
    public private(set) bool $lost = false;

    public function __construct(
        private readonly string $token,
        private readonly int $seconds,
    ) {}

    public function renew(Runs $runs, CallContext $context, string $runId): bool
    {
        if (! $this->lost) {
            $this->lost = ! $runs->renewLease($context, $runId, $this->token, $this->seconds);
        }

        return ! $this->lost;
    }
}

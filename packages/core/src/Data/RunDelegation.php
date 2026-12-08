<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Data;

/**
 * Short-lived host-issued execution delegation bound to one background run outside `v_ai_runs.input`.
 */
final readonly class RunDelegation
{
    /**
     * @param  array<string, mixed>  $claims
     */
    public function __construct(
        public string $delegationId,
        public string $tenantId,
        public string $runId,
        public string $subject,
        public string $issuedAt,
        public string $expiresAt,
        public ?string $activeRoleId = null,
        public array $claims = [],
    ) {}
}

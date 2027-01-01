<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Illuminate\Contracts\Queue\ShouldQueue;

interface QueuedOfficeExecutor extends ResumableOfficeExecutor
{
    public function resumeJob(string $tenantId, string $runId): ShouldQueue;
}

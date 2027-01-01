<?php

declare(strict_types=1);

namespace Vaulter\Ai\LaravelAi;

use Laravel\Ai\Responses\Data\TextUsage;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\Runs;

/** One prompt invocation, including all of its SDK tool rounds. */
final class AgentRunGuard
{
    private int $recordedInput = 0;

    private int $recordedOutput = 0;

    public function __construct(
        private readonly Runs $runs,
        private readonly OfficeDatabase $db,
        private readonly CallContext $context,
        private readonly HostProfile $profile,
        private readonly string $runId,
        private readonly string $lease,
        private readonly int $seconds,
    ) {}

    public function recordRound(TextUsage $usage): void
    {
        if ($usage->inputTokens === 0 && $usage->outputTokens === 0) {
            return;
        }
        $this->check(usage: $usage);
        $this->recordedInput += $usage->inputTokens;
        $this->recordedOutput += $usage->outputTokens;
    }

    public function recordResponse(TextUsage $total, string $text): void
    {
        // The SDK response includes usage already charged before individual tools.
        $this->check(usage: new TextUsage(
            max(0, $total->inputTokens - $this->recordedInput),
            max(0, $total->outputTokens - $this->recordedOutput),
        ), text: $text);
    }

    public function check(?int $maximum = null, ?TextUsage $usage = null, ?string $text = null): void
    {
        $allowed = $this->db->transaction(function () use ($maximum, $usage, $text): bool {
            if (! $this->runs->renewLease($this->context, $this->runId, $this->lease, $this->seconds)) {
                return false;
            }
            if ($usage !== null) {
                $this->runs->recordStep(
                    $this->context, $this->runId, OfficeOperation::Status, 'finished',
                    compactResult: $text === null ? null : ['text' => $text],
                    inputTokens: $usage->inputTokens, outputTokens: $usage->outputTokens,
                );
            }
            if ($this->runs->exceedsUsageBudgetInTransaction($this->context, $this->runId, $this->profile)) {
                $this->runs->stopBudgetInTransaction($this->context, $this->runId, 'budget_exceeded');

                return false;
            }

            return $maximum === null || $this->runs->incrementGenerationAttempts($this->context, $this->runId, $maximum) !== null;
        }, $this->context->tenantId);

        if (! $allowed) {
            throw new AgentRunStopped;
        }
    }
}

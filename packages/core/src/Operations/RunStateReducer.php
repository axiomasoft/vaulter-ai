<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Operations;

use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Data\RunCompletionContract;
use Vaulter\Ai\Core\Enums\OfficeOperation;

/**
 * Pure reducer computing the authoritative v_ai_runs state from persisted v_ai_run_steps.
 */
final readonly class RunStateReducer
{
    /**
     * @param  list<OfficeRunStep>  $steps
     * @param  list<string>  $expectedResources
     * @return 'awaiting_approval'|'partially_applied'|'completed'|'rejected'|'reconcile'
     */
    public function reduce(
        array $steps,
        bool $executionFailed = false,
        array $expectedResources = [],
        ?RunCompletionContract $completion = null,
    ): string {
        if ($completion !== null && $completion->name !== RunCompletionContract::LEGACY) {
            return $this->reduceStrict($steps, $executionFailed, $expectedResources, $completion);
        }
        /** @var array<string, 'verified'|'failed'> $verifyByReceipt */
        $verifyByReceipt = [];
        /** @var array<string, OfficeRunStep> $latestCommitByResource */
        $latestCommitByResource = [];
        /** @var array<string, OfficeRunStep> $latestPrepareByResource */
        $latestPrepareByResource = [];
        $commitStepsCount = 0;

        foreach ($steps as $step) {
            $resourceKey = $step->resourceId ?? ('proposal:'.($step->proposalId ?? 'step:'.$step->stepId));

            if ($step->operation === OfficeOperation::Prepare) {
                $latestPrepareByResource[$resourceKey] = $step;

                continue;
            }

            if ($step->operation === OfficeOperation::Commit) {
                $commitStepsCount++;
                $latestCommitByResource[$resourceKey] = $step;

                continue;
            }

            if ($step->operation === OfficeOperation::Verify) {
                $ok = ($step->compactResult['ok'] ?? null) === true;
                $result = $step->compactResult['result'] ?? null;
                $outcome = is_array($result) ? ($result['outcome'] ?? null) : null;
                $verifiedReceipt = is_array($result) && is_string($result['receipt_id'] ?? null)
                    ? $result['receipt_id']
                    : $step->receiptId;
                if (is_array($result) && ($result['mode'] ?? null) === 'current'
                    && is_string($verifiedReceipt) && $verifiedReceipt !== ''
                    && ($verifyByReceipt[$verifiedReceipt] ?? null) === 'verified') {
                    // A later observation cannot revoke or replace the proof at commit.
                    continue;
                }

                if (is_string($verifiedReceipt) && $verifiedReceipt !== '') {
                    $verifyByReceipt[$verifiedReceipt] = ($step->state === 'verified' && $ok && $outcome === 'passed')
                        ? 'verified'
                        : 'failed';
                } else {
                    $verifyByReceipt['__step:'.$step->stepId] = 'failed';
                }
            }
        }

        $hasWaitingApproval = false;
        $hasWaitingOther = false;
        $hasInFlight = false;
        $hasCommitFailed = false;
        $hasVerifyFailed = false;
        $hasUnverifiedCommit = false;
        $hasRemainingResource = false;
        $committedCount = 0;
        $hasVerifyStep = $verifyByReceipt !== [];

        foreach ($verifyByReceipt as $status) {
            if ($status === 'failed') {
                $hasVerifyFailed = true;
            }
        }

        foreach ($latestCommitByResource as $resourceKey => $step) {
            $prep = $latestPrepareByResource[$resourceKey] ?? null;
            if ($prep !== null && $prep->stepId > $step->stepId) {
                $prepResult = is_array($prep->compactResult['result'] ?? null) ? $prep->compactResult['result'] : [];
                if ($prep->state === 'failed') {
                    $hasRemainingResource = true;
                } elseif (($prepResult['approval'] ?? null) === 'human') {
                    $hasWaitingApproval = true;
                } else {
                    $hasRemainingResource = true;
                }
            }

            if ($step->state === 'waiting') {
                if ($step->safeError === 'approval_required') {
                    $hasWaitingApproval = true;
                } else {
                    $hasWaitingOther = true;
                }
            } elseif (in_array($step->state, ['pending', 'dispatched'], true)) {
                $hasInFlight = true;
            } elseif ($step->state === 'failed') {
                $hasCommitFailed = true;
            } elseif ($step->state === 'finished' || $step->state === 'verified') {
                $committedCount++;
                $receiptId = $step->receiptId ?? '';
                $verifyStatus = $receiptId !== '' ? ($verifyByReceipt[$receiptId] ?? null) : null;
                if ($verifyStatus === 'failed') {
                    $hasVerifyFailed = true;
                } elseif ($hasVerifyStep && ($receiptId === '' || $verifyStatus !== 'verified')) {
                    $hasUnverifiedCommit = true;
                }
            }
        }

        foreach ($latestPrepareByResource as $resourceKey => $prep) {
            if (isset($latestCommitByResource[$resourceKey])) {
                continue;
            }
            $prepResult = is_array($prep->compactResult['result'] ?? null) ? $prep->compactResult['result'] : [];
            if ($prep->state === 'failed') {
                $hasRemainingResource = true;
            } elseif (($prepResult['approval'] ?? null) === 'human') {
                $hasWaitingApproval = true;
            } else {
                $hasRemainingResource = true;
            }
        }

        foreach ($expectedResources as $expectedResourceId) {
            if ($expectedResourceId !== '' && ! isset($latestCommitByResource[$expectedResourceId])) {
                $hasRemainingResource = true;
            }
        }

        return $this->legacyOutcome(
            waiting: $hasWaitingApproval,
            running: $hasInFlight || $hasWaitingOther,
            written: $committedCount > 0,
            failed: $hasCommitFailed || $hasVerifyFailed || $executionFailed,
            remaining: $hasRemainingResource || $hasUnverifiedCommit,
            fallback: $commitStepsCount > 0 || $hasRemainingResource ? 'reconcile' : 'completed',
        );
    }

    /**
     * @template TFallback of string
     *
     * @param  TFallback  $fallback
     * @return 'awaiting_approval'|'partially_applied'|'completed'|'rejected'|'reconcile'|TFallback
     */
    private function legacyOutcome(
        bool $waiting,
        bool $running,
        bool $written,
        bool $failed,
        bool $remaining,
        string $fallback,
    ): string {
        return match (true) {
            $running => 'reconcile',
            $waiting => 'awaiting_approval',
            $written && ($failed || $remaining) => 'partially_applied',
            $written => 'completed',
            $failed => 'rejected',
            default => $fallback,
        };
    }

    /**
     * @param  list<OfficeRunStep>  $steps
     * @param  list<string>  $expectedResources
     * @return 'awaiting_approval'|'partially_applied'|'completed'|'rejected'|'reconcile'
     */
    private function reduceStrict(
        array $steps,
        bool $executionFailed,
        array $expectedResources,
        RunCompletionContract $completion,
    ): string {
        if ($completion->corrupted
            || $completion->name !== RunCompletionContract::REQUIRE_VERIFIED_V1
            || $completion->targetCount === null
            || $completion->targetCount < 1
            || $completion->targetHash === null
            || preg_match('/^[0-9a-f]{64}$/', $completion->targetHash) !== 1) {
            return 'reconcile';
        }
        if ($expectedResources !== [] && ! $completion->matchesTargets($expectedResources)) {
            return 'reconcile';
        }

        $ordered = $steps;
        usort($ordered, static fn (OfficeRunStep $a, OfficeRunStep $b): int => $a->stepId <=> $b->stepId);

        /** @var array<string, list<OfficeRunStep>> $byResource */
        $byResource = [];
        foreach ($ordered as $step) {
            $rid = $step->resourceId;
            if (! is_string($rid) || $rid === '') {
                continue;
            }
            $byResource[$rid][] = $step;
        }

        $hasWaitingApproval = false;
        $hasInFlight = false;
        $hasFailed = false;
        $hasWrite = false;
        /** @var list<string> $verifiedResources */
        $verifiedResources = [];

        foreach ($byResource as $resourceId => $resSteps) {
            /** @var array<string, int> $firstPrepareStep */
            $firstPrepareStep = [];
            /** @var array<string, OfficeRunStep> $prepareByProposal */
            $prepareByProposal = [];
            $latestPrepareFailureStep = 0;

            foreach ($resSteps as $step) {
                if ($step->operation !== OfficeOperation::Prepare) {
                    continue;
                }
                $ok = ($step->compactResult['ok'] ?? null) === true || in_array($step->state, ['finished', 'verified'], true);
                if ($ok && is_string($step->proposalId) && $step->proposalId !== '') {
                    if (! isset($firstPrepareStep[$step->proposalId])) {
                        $firstPrepareStep[$step->proposalId] = $step->stepId;
                        $prepareByProposal[$step->proposalId] = $step;
                    }
                } elseif ($step->state === 'failed') {
                    $latestPrepareFailureStep = max($latestPrepareFailureStep, $step->stepId);
                }
            }

            if ($firstPrepareStep === []) {
                if ($latestPrepareFailureStep > 0) {
                    $hasFailed = true;
                }

                continue;
            }

            $currentProposalId = '';
            $maxFirstStep = -1;
            foreach ($firstPrepareStep as $pid => $firstStep) {
                if ($firstStep > $maxFirstStep) {
                    $maxFirstStep = $firstStep;
                    $currentProposalId = $pid;
                }
            }

            if ($latestPrepareFailureStep > $maxFirstStep) {
                $hasFailed = true;

                continue;
            }

            $prep = $prepareByProposal[$currentProposalId];
            $prepResult = is_array($prep->compactResult['result'] ?? null) ? $prep->compactResult['result'] : [];

            $latestCommit = null;
            foreach ($resSteps as $step) {
                if ($step->operation === OfficeOperation::Commit && $step->proposalId === $currentProposalId) {
                    $latestCommit = $step;
                }
            }

            if ($latestCommit === null) {
                if (($prepResult['approval'] ?? null) === 'human') {
                    $hasWaitingApproval = true;
                } else {
                    $hasInFlight = true;
                }

                continue;
            }

            if ($latestCommit->state === 'waiting') {
                if ($latestCommit->safeError === 'approval_required') {
                    $hasWaitingApproval = true;
                } else {
                    $hasInFlight = true;
                }

                continue;
            }

            if (in_array($latestCommit->state, ['pending', 'dispatched'], true)) {
                $hasInFlight = true;

                continue;
            }

            if ($latestCommit->state === 'failed') {
                $hasFailed = true;

                continue;
            }

            if (in_array($latestCommit->state, ['finished', 'verified'], true)) {
                $commitResult = is_array($latestCommit->compactResult['result'] ?? null)
                    ? $latestCommit->compactResult['result']
                    : [];
                $receiptId = is_string($commitResult['receipt_id'] ?? null) && $commitResult['receipt_id'] !== ''
                    ? $commitResult['receipt_id']
                    : $latestCommit->receiptId;
                $commitMarker = is_array($commitResult['marker'] ?? null) ? $commitResult['marker'] : null;

                if (! is_string($receiptId) || $receiptId === '' || $commitMarker === null) {
                    $hasInFlight = true;

                    continue;
                }

                $hasWrite = true;
                $verifiedCurrent = false;
                foreach ($resSteps as $step) {
                    if ($step->operation !== OfficeOperation::Verify) {
                        continue;
                    }
                    if ($step->state !== 'verified' || ($step->compactResult['ok'] ?? null) !== true) {
                        continue;
                    }
                    $vr = is_array($step->compactResult['result'] ?? null) ? $step->compactResult['result'] : [];
                    if (($vr['mode'] ?? null) !== 'at_commit' || ($vr['outcome'] ?? null) !== 'passed') {
                        continue;
                    }
                    $verifyReceipt = is_string($vr['receipt_id'] ?? null) ? $vr['receipt_id'] : null;
                    if ($verifyReceipt !== $receiptId || ($step->receiptId !== null && $step->receiptId !== '' && $step->receiptId !== $receiptId)) {
                        continue;
                    }
                    if ($step->proposalId !== null && $step->proposalId !== '' && $step->proposalId !== $currentProposalId) {
                        continue;
                    }
                    $verifyMarker = is_array($vr['marker'] ?? null) ? $vr['marker'] : null;
                    if ($verifyMarker === null
                        || ($verifyMarker['generation'] ?? null) !== ($commitMarker['generation'] ?? null)
                        || ($verifyMarker['position'] ?? null) !== ($commitMarker['position'] ?? null)) {
                        continue;
                    }
                    $verifiedCurrent = true;
                    break;
                }

                if ($verifiedCurrent) {
                    $verifiedResources[] = strval($resourceId);
                } else {
                    $hasInFlight = true;
                }
            }
        }

        return $this->strictOutcome(
            $completion, $verifiedResources, $hasWaitingApproval, $hasInFlight, $hasWrite, $hasFailed || $executionFailed,
        );
    }

    /**
     * @param  list<string>  $verifiedResources
     * @return 'awaiting_approval'|'partially_applied'|'completed'|'rejected'|'reconcile'
     */
    private function strictOutcome(
        RunCompletionContract $completion,
        array $verifiedResources,
        bool $waiting,
        bool $running,
        bool $written,
        bool $failed,
    ): string {
        return match (true) {
            $completion->corrupted => 'reconcile',
            $waiting => 'awaiting_approval',
            $written && $failed => 'partially_applied',
            $running => 'reconcile',
            $completion->matchesTargets($verifiedResources) => 'completed',
            ! $written && $failed => 'rejected',
            default => 'reconcile',
        };
    }

    public static function terminal(string $state): bool
    {
        return in_array($state, ['completed', 'rejected', 'cancelled'], true);
    }

    /**
     * Project already authorized owner observations. Never persist this viewer-specific state.
     *
     * @param  list<array<string, mixed>>  $resources
     * @return array{state:string,can_resume:bool,summary:array<string,int>,confirmed_steps:list<array<string,mixed>>,remaining_steps:list<array<string,mixed>>,resources:list<array<string,mixed>>}
     */
    public function project(string $stored, ?RunCompletionContract $completion, array $resources, ?string $limitReason = null): array
    {
        $strict = $completion !== null && $completion->name !== RunCompletionContract::LEGACY;
        $waiting = $conflicts = 0;
        $running = $failed = $written = $pending = false;
        $confirmed = $remaining = $verified = [];
        foreach ($resources as $index => $resource) {
            $status = $resource['status'] ?? 'pending';
            $accepted = false;
            if ($status === 'awaiting_approval') {
                $waiting++;
            } elseif (in_array($status, ['pending_dispatch', 'running'], true)) {
                $running = true;
            } elseif (in_array($status, ['conflict', 'failed', 'unavailable'], true)) {
                $failed = true;
                if ($status === 'conflict') {
                    $conflicts++;
                }
            } elseif (in_array($status, ['completed', 'committed'], true)) {
                $written = true;
                $proof = $resource['verification'] ?? null;
                $accepted = ! $strict || ($status === 'completed' && is_array($proof)
                    && ($proof['status'] ?? null) === 'passed' && ($proof['mode'] ?? null) === 'at_commit'
                    && ($proof['outcome'] ?? null) === 'passed' && is_string($resource['resource_id'] ?? null));
                if (! $accepted) {
                    $pending = true;
                } elseif ($strict && is_string($resource['resource_id'] ?? null)) {
                    $verified[] = $resource['resource_id'];
                }
            } else {
                $pending = true;
            }
            if ($accepted) {
                $confirmed[] = $resource;
            } else {
                $remaining[$index] = $resource;
            }
        }

        // A visible decision takes precedence over another dispatch in the legacy UI.
        $state = $strict
            ? $this->strictOutcome($completion, $verified, $waiting > 0, $running || $pending, $written, $failed)
            : $this->legacyOutcome($waiting > 0, $running && $waiting === 0, $written, $failed, $pending, $stored);
        // An older resource observation cannot reopen a settled run. Missing access
        // or strict evidence still prevents displaying an unproven completion.
        $terminal = self::terminal($stored);
        if ($stored === 'cancelled' || $stored === 'rejected'
            || ($stored === 'completed' && ! $failed && ! $strict)) {
            $state = $stored;
        }
        if ($limitReason !== null && $stored !== 'cancelled') {
            $state = $written ? 'partially_applied' : 'rejected';
            $terminal = true;
        }
        if ($terminal || $state === 'completed') {
            foreach ($remaining as $index => $resource) {
                $remaining[$index]['can_continue'] = $resources[$index]['can_continue'] = false;
            }
        }

        return [
            'state' => $state,
            'can_resume' => ! $terminal && in_array($state, ['queued', 'running', 'partially_applied', 'reconcile'], true),
            'summary' => [
                'total_resources' => count($resources),
                'confirmed_count' => count($confirmed),
                'remaining_count' => count($remaining),
                'awaiting_approval_count' => $waiting,
                'conflict_count' => $conflicts,
            ],
            'confirmed_steps' => $confirmed,
            'remaining_steps' => array_values($remaining),
            'resources' => $resources,
        ];
    }
}

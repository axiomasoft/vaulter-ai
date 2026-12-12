<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use DateTimeImmutable;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Data\RunCompletionContract;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Protocol\ProposalDigest;

/**
 * Reserves bound prepare steps for external MCP multi-resource draft runs (P5.4).
 */
final readonly class ExternalDraftRun
{
    public const string CHANNEL = 'mcp-office';

    public function __construct(
        private Runs $runs,
        private Proposals $proposals,
        private OwnerRoutes $routes,
        private ResourceDirectory $directory,
        private HostPolicy $policy,
        private OfficeDatabase $db,
        private Clock $clock,
    ) {}

    /**
     * @param  list<array{resource_id: string, command: string}>  $targets
     * @return array{run_id: string, steps: list<array{step_id: int, resource_id: string, command: string, attempt: int}>}
     */
    public function reserve(CallContext $context, string $sourceEventId, array $targets): array
    {
        if ($sourceEventId === '' || $targets === []) {
            throw OfficeException::invalidInput('source_event_id and targets are required.');
        }

        $seenPairs = [];
        $normalized = [];
        $manifestTargets = [];
        $resourceIds = [];
        foreach ($targets as $target) {
            $rid = $target['resource_id'];
            $cmd = $target['command'];
            if ($rid === '' || $cmd === '') {
                throw OfficeException::invalidInput('Each target requires resource_id and command.');
            }
            $pairKey = $rid."\0".$cmd;
            if (isset($seenPairs[$pairKey])) {
                throw OfficeException::invalidInput('Duplicate (resource_id, command) target in external draft run.');
            }
            $seenPairs[$pairKey] = true;
            $normalized[] = ['resource_id' => $rid, 'command' => $cmd];
            $manifestTargets[] = (object) ['resource_id' => $rid, 'command' => $cmd];
            $resourceIds[$rid] = true;
        }

        $profile = $this->policy->profile($context);
        $expectedResourceIds = array_keys($resourceIds);
        $manifestHash = hash('sha256', ProposalDigest::canonicalize($manifestTargets));

        $run = $this->runs->createOrFind(
            context: $context,
            channel: self::CHANNEL,
            sourceEventId: $sourceEventId,
            profileRevision: $profile->revision,
            inputPayload: [
                'targets' => $normalized,
                'target_count' => count($normalized),
                'manifest_hash' => $manifestHash,
            ],
            completionContract: RunCompletionContract::REQUIRE_VERIFIED_V1,
            expectedResourceIds: $expectedResourceIds,
        );

        return $this->db->transaction(function () use ($context, $run, $normalized, $manifestHash): array {
            $lockedRun = $this->runs->findLocked($context, $run->runId);
            if ($lockedRun === null || $lockedRun->channel !== self::CHANNEL) {
                throw OfficeException::resourceUnavailable();
            }

            $storedHash = is_string($lockedRun->input['manifest_hash'] ?? null) ? $lockedRun->input['manifest_hash'] : null;
            if ($storedHash !== null && ! hash_equals($storedHash, $manifestHash)) {
                throw OfficeException::idempotencyConflict('External run targets do not match existing run manifest.');
            }

            $existingSteps = $this->runs->listSteps($context, $lockedRun->runId);
            $stepsOut = [];
            foreach ($normalized as $target) {
                $rid = $target['resource_id'];
                $cmd = $target['command'];
                if ($this->directory->findAccessible($context, $rid, 'edit') === null) {
                    throw OfficeException::resourceUnavailable();
                }

                $actionKey = $this->actionKey($rid, $cmd, 1);
                $step = $this->findStepByActionKey($existingSteps, $actionKey);
                if ($step === null) {
                    $this->runs->admitTool($context, $lockedRun->runId, OfficeOperation::Prepare);
                    $step = $this->runs->recordStep(
                        context: $context,
                        runId: $lockedRun->runId,
                        operation: OfficeOperation::Prepare,
                        state: 'pending',
                        resourceId: $rid,
                        executorActionKey: $actionKey,
                        resumeInput: ['resource_id' => $rid, 'command' => $cmd, 'attempt' => 1],
                    );
                }

                $stepsOut[] = [
                    'step_id' => $step->stepId,
                    'resource_id' => $rid,
                    'command' => $cmd,
                    'attempt' => 1,
                ];
            }

            return ['run_id' => $lockedRun->runId, 'steps' => $stepsOut];
        }, $context->tenantId);
    }

    /**
     * @return array{run_id: string, steps: list<array{step_id: int, resource_id: string, command: string, attempt: int}>}
     */
    public function retryTarget(CallContext $context, string $runId, int $previousStepId): array
    {
        return $this->db->transaction(function () use ($context, $runId, $previousStepId): array {
            $locked = $this->runs->lockPrepareStepInTransaction($context, $runId, $previousStepId);
            if ($locked === null) {
                throw OfficeException::resourceUnavailable();
            }

            $run = $locked['run'];
            $prev = $locked['step'];
            $steps = $locked['steps'];

            if ($run->channel !== self::CHANNEL || $prev->operation !== OfficeOperation::Prepare || $prev->resourceId === null) {
                throw OfficeException::resourceUnavailable();
            }

            $resourceId = $prev->resourceId;
            $command = is_string($prev->resumeInput['command'] ?? null) ? $prev->resumeInput['command'] : '';
            if ($command === '') {
                foreach ($locked['expected_targets'] as $target) {
                    if ($target['resource_id'] === $resourceId) {
                        $command = $target['command'];
                        break;
                    }
                }
            }
            if ($command === '') {
                throw OfficeException::resourceUnavailable();
            }

            // If an immediate successor for previous_step_id already exists, return it idempotently.
            foreach ($steps as $candidate) {
                $candidatePrevId = $candidate->resumeInput['previous_step_id'] ?? null;
                $candidateAttempt = $candidate->resumeInput['attempt'] ?? null;
                if ($candidate->operation === OfficeOperation::Prepare
                    && $candidate->resourceId === $resourceId
                    && is_int($candidatePrevId)
                    && $candidatePrevId === $previousStepId) {
                    return [
                        'run_id' => $run->runId,
                        'steps' => [[
                            'step_id' => $candidate->stepId,
                            'resource_id' => $resourceId,
                            'command' => $command,
                            'attempt' => is_int($candidateAttempt) ? $candidateAttempt : 2,
                        ]],
                    ];
                }
            }

            // Must be the latest prepare step for this resource and in a terminal failed/rejected/expired state.
            $latestForResource = null;
            foreach ($steps as $candidate) {
                if ($candidate->operation === OfficeOperation::Prepare && $candidate->resourceId === $resourceId) {
                    $latestForResource = $candidate;
                }
            }
            if ($latestForResource === null || $latestForResource->stepId !== $previousStepId) {
                throw OfficeException::preconditionFailed('Only the latest attempt for this target can be retried.');
            }

            $canRetry = false;
            if ($prev->proposalId !== null && $prev->proposalId !== '') {
                $route = $this->routes->forProposal($context, $prev->proposalId);
                if ($route?->receiptId !== null) {
                    throw OfficeException::preconditionFailed('Target already committed.');
                }
                $proposal = $this->proposals->find($context, $resourceId, $prev->proposalId);
                $commitStep = $this->runs->findCommitStepByProposal($context, $run->runId, $prev->proposalId);
                $expiredPending = $proposal !== null
                    && $proposal->decision === 'pending'
                    && new DateTimeImmutable($proposal->plan->expiresAt) <= $this->clock->now();
                if ($proposal !== null && ($proposal->decision === 'rejected' || $commitStep?->state === 'failed' || $expiredPending)) {
                    $canRetry = true;
                }
            }
            if (! $canRetry) {
                throw OfficeException::preconditionFailed('Previous step is still active or not retryable.');
            }

            $rawPrevAttempt = $prev->resumeInput['attempt'] ?? null;
            $prevAttempt = is_int($rawPrevAttempt) ? $rawPrevAttempt : 1;
            $nextAttempt = $prevAttempt + 1;
            $actionKey = $this->actionKey($resourceId, $command, $nextAttempt);
            $this->runs->admitTool($context, $runId, OfficeOperation::Prepare);
            $newStep = $this->runs->recordStep(
                context: $context,
                runId: $run->runId,
                operation: OfficeOperation::Prepare,
                state: 'pending',
                resourceId: $resourceId,
                executorActionKey: $actionKey,
                resumeInput: [
                    'resource_id' => $resourceId,
                    'command' => $command,
                    'attempt' => $nextAttempt,
                    'previous_step_id' => $previousStepId,
                ],
            );

            return [
                'run_id' => $run->runId,
                'steps' => [[
                    'step_id' => $newStep->stepId,
                    'resource_id' => $resourceId,
                    'command' => $command,
                    'attempt' => $nextAttempt,
                ]],
            ];
        }, $context->tenantId);
    }

    private function actionKey(string $resourceId, string $command, int $attempt): string
    {
        return hash('sha256', ProposalDigest::canonicalize([$resourceId, $command, $attempt]));
    }

    /**
     * @param  list<OfficeRunStep>  $steps
     */
    private function findStepByActionKey(array $steps, string $actionKey): ?OfficeRunStep
    {
        foreach ($steps as $step) {
            if ($step->executorActionKey === $actionKey) {
                return $step;
            }
        }

        return null;
    }
}

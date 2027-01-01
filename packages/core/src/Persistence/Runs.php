<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use RuntimeException;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\OfficeRun;
use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Data\RunCompletionContract;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\RunStateReducer;

/**
 * Durable run and step ledger over v_ai_runs, v_ai_run_inputs, and v_ai_run_steps.
 */
final readonly class Runs
{
    public const array ACTIVE_STATES = ['queued', 'running', 'awaiting_approval', 'partially_applied', 'reconcile'];

    public function __construct(
        private OfficeDatabase $db,
        private PayloadCipher $cipher,
        private Clock $clock,
        private ?RunControls $controls = null,
    ) {}

    /**
     * @param  array<string, mixed>  $inputPayload
     * @param  list<string>  $expectedResourceIds
     */
    public function createOrFind(
        CallContext $context,
        string $channel,
        string $sourceEventId,
        string $profileRevision,
        array $inputPayload,
        ?int $inputTtlSeconds = null,
        string $completionContract = RunCompletionContract::LEGACY,
        array $expectedResourceIds = [],
        ?bool $workerManaged = null,
    ): OfficeRun {
        if ($channel === '' || $sourceEventId === '' || $profileRevision === '') {
            throw OfficeException::invalidInput('Run channel, source_event_id, and profile_revision are required.');
        }

        $contract = $completionContract === RunCompletionContract::LEGACY
            ? RunCompletionContract::legacy()
            : ($completionContract === RunCompletionContract::REQUIRE_VERIFIED_V1
                ? RunCompletionContract::requireVerified($expectedResourceIds)
                : throw OfficeException::invalidInput("Unknown completion contract [{$completionContract}]."));

        return $this->db->transaction(function () use (
            $context,
            $channel,
            $sourceEventId,
            $profileRevision,
            $inputPayload,
            $inputTtlSeconds,
            $workerManaged,
            $contract,
        ): OfficeRun {
            $existing = $this->scopedRunQuery($context)
                ->where('channel', $channel)
                ->where('source_event_id', $sourceEventId)
                ->first();
            if ($existing !== null) {
                $hydrated = $this->hydrateRun($context, $existing);
                $existingContract = $hydrated->completion ?? RunCompletionContract::legacy();
                if ($existingContract->corrupted
                    || $existingContract->name !== $contract->name
                    || $existingContract->targetCount !== $contract->targetCount
                    || $existingContract->targetHash !== $contract->targetHash) {
                    throw new OfficeException(ErrorCode::IdempotencyConflict, 'Run completion contract mismatch.');
                }

                return $hydrated;
            }

            $runId = $this->db->newUuid();
            $now = $this->db->clockNow($this->clock);
            $stamp = $this->db->utcTimestamp($now);
            $controls = $this->controls?->initial($context, $now, $inputTtlSeconds) ?? [
                'context_until' => $this->db->utcTimestamp($now->modify('+'.($inputTtlSeconds ?? 604800).' seconds')),
            ];
            $inserted = $this->db->query('ai_runs')->insertOrIgnore($controls + [
                'run_id' => $runId,
                'tenant_id' => $context->tenantId,
                'project_scope' => $context->projectScope,
                'effective_subject' => $context->effectiveSubject,
                'channel' => $channel,
                'source_event_id' => $sourceEventId,
                'profile_revision' => $profileRevision,
                'state' => 'queued',
                'completion_contract' => $contract->name,
                'completion_target_count' => $contract->targetCount,
                'completion_target_hash' => $contract->targetHash,
                'created_at' => $stamp,
                'updated_at' => $stamp,
                'worker_managed' => $workerManaged ?? $channel === 'chat',
                'next_attempt_at' => $stamp,
            ]);

            if ($inserted === 1) {
                $encrypted = $this->cipher->encrypt(
                    $inputPayload,
                    $this->inputAad($context, $runId),
                );
                $this->db->query('ai_run_inputs')->insert([
                    'run_id' => $runId,
                    'key_id' => $encrypted['key_id'],
                    'encrypted_request' => $this->db->binaryLiteral($encrypted['ciphertext']),
                    'expires_at' => $controls['context_until'],
                ]);
            }

            $row = $this->scopedRunQuery($context)
                ->where('channel', $channel)
                ->where('source_event_id', $sourceEventId)
                ->first();
            if ($row === null) {
                throw new RuntimeException('Failed to persist Office run.');
            }

            return $this->hydrateRun($context, $row);
        }, $context->tenantId);
    }

    /** @phpstan-impure */
    public function find(CallContext $context, string $runId): ?OfficeRun
    {
        if (! $this->isLowerUuid($runId)) {
            return null;
        }

        return $this->db->transaction(function () use ($context, $runId): ?OfficeRun {
            $row = $this->scopedRunQuery($context)->where('run_id', $runId)->first();

            return $row === null ? null : $this->hydrateRun($context, $row);
        }, $context->tenantId);
    }

    /**
     * Find a run within the caller's tenant and project scope regardless of initiator subject.
     *
     * @phpstan-impure
     */
    public function findInScope(CallContext $viewer, string $runId): ?OfficeRun
    {
        if (! $this->isLowerUuid($runId)) {
            return null;
        }

        return $this->db->transaction(function () use ($viewer, $runId): ?OfficeRun {
            $row = $this->db->query('ai_runs')
                ->where('tenant_id', $viewer->tenantId)
                ->where('project_scope', $viewer->projectScope)
                ->where('run_id', $runId)
                ->first();

            return $row === null ? null : $this->hydrateRunRow($row);
        }, $viewer->tenantId);
    }

    /**
     * List all steps for a run in the caller's tenant and project scope.
     *
     * @phpstan-impure
     *
     * @return list<OfficeRunStep>
     */
    public function listStepsInScope(CallContext $viewer, string $runId): array
    {
        if (! $this->isLowerUuid($runId)) {
            return [];
        }

        return $this->db->transaction(function () use ($viewer, $runId): array {
            $exists = $this->db->query('ai_runs')
                ->where('tenant_id', $viewer->tenantId)
                ->where('project_scope', $viewer->projectScope)
                ->where('run_id', $runId)
                ->exists();
            if (! $exists) {
                return [];
            }

            return $this->orderedStepsInTransaction($runId);
        }, $viewer->tenantId);
    }

    /**
     * Find the latest run step referencing $proposalId within the caller's tenant and project scope.
     *
     * @phpstan-impure
     */
    public function findLatestStepForProposalInScope(CallContext $viewer, string $proposalId, ?OfficeOperation $operation = null): ?OfficeRunStep
    {
        if (! $this->isLowerUuid($proposalId)) {
            return null;
        }

        return $this->db->transaction(function () use ($viewer, $proposalId, $operation): ?OfficeRunStep {
            $runsTable = $this->db->table('ai_runs');
            $stepsTable = $this->db->table('ai_run_steps');
            $query = $this->db->connection()->table($stepsTable)
                ->join($runsTable, $runsTable.'.run_id', '=', $stepsTable.'.run_id')
                ->where($runsTable.'.tenant_id', $viewer->tenantId)
                ->where($runsTable.'.project_scope', $viewer->projectScope)
                ->where($stepsTable.'.proposal_id', $proposalId)
                ->select($stepsTable.'.*');
            if ($operation !== null) {
                $query->where($stepsTable.'.operation', $operation->value);
            }
            $row = $query->orderByDesc($stepsTable.'.step_id')->first();

            return $row === null ? null : $this->hydrateStep($row);
        }, $viewer->tenantId);
    }

    /**
     * Synchronize linked commit run steps and parent run state inside an active CORE transaction.
     *
     * @param  'pending'|'dispatched'|'waiting'|'verified'|'failed'|'finished'  $stepState
     * @param  array<string, mixed>|null  $compactResult
     */
    public function syncProposalOutcomeInTransaction(
        CallContext $context,
        string $proposalId,
        string $stepState,
        ?string $receiptId = null,
        ?string $safeError = null,
        ?array $compactResult = null,
    ): void {
        if (! $this->isLowerUuid($proposalId)) {
            return;
        }

        $runsTable = $this->db->table('ai_runs');
        $stepsTable = $this->db->table('ai_run_steps');
        $matching = $this->db->connection()->table($stepsTable)
            ->join($runsTable, $runsTable.'.run_id', '=', $stepsTable.'.run_id')
            ->where($runsTable.'.tenant_id', $context->tenantId)
            ->where($runsTable.'.project_scope', $context->projectScope)
            ->where($runsTable.'.effective_subject', $context->effectiveSubject)
            ->where($runsTable.'.channel', '!=', 'chat')
            ->where($stepsTable.'.proposal_id', $proposalId)
            ->where($stepsTable.'.operation', OfficeOperation::Commit->value)
            ->select($stepsTable.'.*')
            ->get();

        if ($matching->isEmpty()) {
            return;
        }

        $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));
        /** @var array<string, true> $touchedRuns */
        $touchedRuns = [];

        foreach ($matching as $row) {
            $runId = QueryRecord::str($row, 'run_id');
            $stepId = QueryRecord::int($row, 'step_id');
            $touchedRuns[$runId] = true;

            $updates = [
                'state' => $stepState,
                'updated_at' => $now,
                'safe_error' => $safeError,
            ];
            if ($receiptId !== null) {
                $updates['receipt_id'] = $receiptId;
            }
            if ($compactResult !== null) {
                $aad = $this->stepAad($runId, $stepId);
                $enc = $this->cipher->encrypt($compactResult, $aad);
                $updates['key_id'] = $enc['key_id'];
                $updates['encrypted_compact_result'] = $this->db->binaryLiteral($enc['ciphertext']);
                $existingKeyId = QueryRecord::raw($row, 'key_id');
                $existingResume = QueryRecord::raw($row, 'encrypted_resume_input');
                if (is_string($existingKeyId) && $existingKeyId !== '' && $existingResume !== null) {
                    try {
                        $decodedResume = $this->cipher->decrypt(
                            $existingKeyId,
                            $this->db->decodeBinary($existingResume),
                            $aad,
                        );
                        $reEnc = $this->cipher->encrypt($decodedResume, $aad);
                        $updates['encrypted_resume_input'] = $this->db->binaryLiteral($reEnc['ciphertext']);
                    } catch (RuntimeException) {
                        // Ignore unreadable prior resume payload.
                    }
                }
            }

            $stepQuery = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('step_id', $stepId);
            if ($receiptId === null) {
                $stepQuery->whereNull('receipt_id');
            } else {
                $stepQuery->where(static fn (Builder $q): Builder => $q->whereNull('receipt_id')->orWhere('receipt_id', $receiptId));
            }
            $stepQuery->update($updates);
        }

        foreach (array_keys($touchedRuns) as $runId) {
            $runRow = $this->db->query('ai_runs')->where('run_id', $runId)->first();
            if ($runRow === null) {
                continue;
            }
            $this->syncStateInTransaction($this->hydrateRunRow($runRow), $this->orderedStepsInTransaction($runId), $now);
        }
    }

    /**
     * Synchronize linked commit run steps and parent run state in a fresh CORE transaction.
     *
     * @param  'pending'|'dispatched'|'waiting'|'verified'|'failed'|'finished'  $stepState
     * @param  array<string, mixed>|null  $compactResult
     */
    public function syncProposalOutcome(
        CallContext $context,
        string $proposalId,
        string $stepState,
        ?string $receiptId = null,
        ?string $safeError = null,
        ?array $compactResult = null,
    ): void {
        $this->db->transaction(function () use ($context, $proposalId, $stepState, $receiptId, $safeError, $compactResult): void {
            $this->syncProposalOutcomeInTransaction($context, $proposalId, $stepState, $receiptId, $safeError, $compactResult);
        }, $context->tenantId);
    }

    /**
     * Record a verify step for any run linked to $proposalId and reconcile the run state.
     *
     * @param  array<string, mixed>  $compactResult
     */
    public function recordVerifyForProposalRuns(
        CallContext $context,
        string $proposalId,
        string $resourceId,
        string $receiptId,
        bool $passed,
        array $compactResult,
        ?string $safeError = null,
        ?int $responseBytes = null,
        ?int $latencyMs = null,
    ): void {
        if (! $this->isLowerUuid($proposalId)) {
            return;
        }

        $this->db->transaction(function () use (
            $context,
            $proposalId,
            $resourceId,
            $receiptId,
            $passed,
            $compactResult,
            $safeError,
            $responseBytes,
            $latencyMs,
        ): void {
            $runsTable = $this->db->table('ai_runs');
            $stepsTable = $this->db->table('ai_run_steps');
            $runRows = $this->db->connection()->table($stepsTable)
                ->join($runsTable, $runsTable.'.run_id', '=', $stepsTable.'.run_id')
                ->where($runsTable.'.tenant_id', $context->tenantId)
                ->where($runsTable.'.project_scope', $context->projectScope)
                ->where($runsTable.'.effective_subject', $context->effectiveSubject)
                ->whereNotIn($runsTable.'.channel', ['agentools', 'chat'])
                ->where($stepsTable.'.proposal_id', $proposalId)
                ->where($stepsTable.'.operation', OfficeOperation::Commit->value)
                ->distinct()
                ->orderBy($runsTable.'.run_id')
                ->pluck($runsTable.'.run_id');

            $now = $this->db->utcTimestamp($this->db->clockNow($this->clock));
            foreach ($runRows as $rawRunId) {
                if (! is_string($rawRunId) || ! $this->isLowerUuid($rawRunId)) {
                    continue;
                }
                $runQuery = $this->db->query('ai_runs')->where('run_id', $rawRunId);
                if ($this->db->driver() === 'pgsql') {
                    $runQuery->lockForUpdate();
                }
                $runRow = $runQuery->first();
                if ($runRow === null) {
                    continue;
                }
                $hydratedRun = $this->hydrateRunRow($runRow);
                $hydratedSteps = $this->orderedStepsInTransaction($rawRunId);
                $targetMode = is_array($compactResult['result'] ?? null) ? ($compactResult['result']['mode'] ?? 'at_commit') : 'at_commit';
                $targetMarker = is_array($compactResult['result'] ?? null) && is_array($compactResult['result']['marker'] ?? null)
                    ? $compactResult['result']['marker']
                    : null;
                $alreadyVerified = false;
                foreach ($hydratedSteps as $existingStep) {
                    if ($existingStep->operation !== OfficeOperation::Verify || $existingStep->state !== 'verified') {
                        continue;
                    }
                    if (($existingStep->compactResult['ok'] ?? null) !== true) {
                        continue;
                    }
                    $vr = is_array($existingStep->compactResult['result'] ?? null) ? $existingStep->compactResult['result'] : [];
                    if (($vr['receipt_id'] ?? $existingStep->receiptId) !== $receiptId
                        || ($vr['mode'] ?? null) !== $targetMode
                        || ($vr['outcome'] ?? null) !== 'passed') {
                        continue;
                    }
                    $vrMarker = is_array($vr['marker'] ?? null) ? $vr['marker'] : [];
                    if ($targetMarker !== null && (
                        ($vrMarker['generation'] ?? null) !== ($targetMarker['generation'] ?? null)
                        || ($vrMarker['position'] ?? null) !== ($targetMarker['position'] ?? null)
                    )) {
                        continue;
                    }
                    $alreadyVerified = true;
                    break;
                }
                if (! $alreadyVerified) {
                    $stepId = $this->nextStepIdInTransaction($rawRunId);
                    $enc = $this->cipher->encrypt($compactResult, $this->stepAad($rawRunId, $stepId));
                    $this->lockStepProposal($proposalId);
                    $this->db->query('ai_run_steps')->insert([
                        'run_id' => $rawRunId,
                        'step_id' => $stepId,
                        'operation' => OfficeOperation::Verify->value,
                        'resource_id' => $resourceId,
                        'proposal_id' => $proposalId,
                        'command_id' => null,
                        'receipt_id' => $receiptId,
                        'executor_action_key' => null,
                        'state' => $passed ? 'verified' : 'failed',
                        ...($passed ? $this->proof($compactResult, $receiptId) : []),
                        'input_tokens' => null,
                        'output_tokens' => null,
                        'response_bytes' => $responseBytes,
                        'latency_ms' => $latencyMs,
                        'safe_error' => $safeError,
                        'created_at' => $now,
                        'updated_at' => $now,
                        'key_id' => $enc['key_id'],
                        'encrypted_resume_input' => null,
                        'encrypted_compact_result' => $this->db->binaryLiteral($enc['ciphertext']),
                    ]);
                    $newStepRow = $this->db->query('ai_run_steps')->where('run_id', $rawRunId)->where('step_id', $stepId)->first();
                    if ($newStepRow !== null) {
                        $hydratedSteps[] = $this->hydrateStep($newStepRow);
                    }
                }
                $this->syncStateInTransaction($hydratedRun, $hydratedSteps, $now);
            }
        }, $context->tenantId);
    }

    /** @return list<OfficeRunStep> */
    private function orderedStepsInTransaction(string $runId): array
    {
        $steps = [];
        foreach ($this->db->query('ai_run_steps')->where('run_id', $runId)->orderBy('step_id')->get() as $row) {
            $steps[] = $this->hydrateStep($row);
        }

        return $steps;
    }

    /** @param  list<OfficeRunStep>  $steps */
    private function syncStateInTransaction(OfficeRun $run, array $steps, string $now): void
    {
        $state = (new RunStateReducer)->reduce(
            $steps, expectedResources: $this->extractExpectedResources($run->input), completion: $run->completion,
        );
        // AgenTools finishes the provider turn after the owner has returned a receipt.
        if ($state === 'completed' && $run->channel === 'agentools') {
            $state = 'reconcile';
        }
        $this->db->query('ai_runs')
            ->where('run_id', $run->runId)
            ->whereNull('lease_token')
            ->where('cancel_requested', false)
            ->update(['state' => $state, 'updated_at' => $now]);
    }

    /**
     * @param  array<string, mixed>|null  $input
     * @return list<string>
     */
    private function extractExpectedResources(?array $input): array
    {
        if ($input === null || ! is_array($input['draft_items'] ?? null)) {
            return [];
        }

        $resources = [];
        foreach ($input['draft_items'] as $item) {
            if (is_array($item) && is_string($item['resource_id'] ?? null) && $item['resource_id'] !== '') {
                $resources[] = $item['resource_id'];
            }
        }

        return array_values(array_unique($resources));
    }

    public function consumeRecovery(CallContext $context, string $runId, string $reservedUntil, ?string $runUpdatedAt = null): bool
    {
        $stamp = $this->db->utcTimestamp($this->db->clockNow($this->clock));

        return $this->db->transaction(fn (): bool => $this->scopedRunQuery($context)
            ->where('run_id', $runId)
            ->where(static fn (Builder $states): Builder => $states->whereIn('state', ['queued', 'reconcile'])
                ->orWhere(static fn (Builder $waiting): Builder => $waiting->where('channel', 'chat')->where('state', 'awaiting_approval')))
            ->whereNull('lease_token')->where('cancel_requested', false)
            // Republishing extends the reservation without changing the run version.
            ->where('worker_managed', true)
            ->when($runUpdatedAt !== null, fn (Builder $query): Builder => $query->where('updated_at', $runUpdatedAt))
            ->where('next_attempt_at', $runUpdatedAt === null ? '=' : '>=', $reservedUntil)
            ->update(['next_attempt_at' => $stamp, 'updated_at' => $stamp]) === 1,
            $context->tenantId);
    }

    public function claimLease(CallContext $context, string $runId, int $leaseSeconds = 90, bool $pollTool = false): ?string
    {
        if (! $this->isLowerUuid($runId)) {
            return null;
        }

        return $this->db->transaction(function () use ($context, $runId, $leaseSeconds, $pollTool): ?string {
            $query = $this->scopedRunQuery($context)->where('run_id', $runId);
            if ($this->db->driver() === 'pgsql' && (clone $query)->lockForUpdate()->first(['run_id']) === null) {
                return null;
            }

            $now = $this->db->clockNow($this->clock);
            $stamp = $this->db->utcTimestamp($now);
            $leaseToken = $this->db->newUuid();
            $leaseUntil = $this->db->utcTimestamp($now->modify('+'.$leaseSeconds.' seconds'));

            $updated = $query
                ->whereIn('state', self::ACTIVE_STATES)
                ->where(function (Builder $due) use ($stamp, $pollTool, $runId): void {
                    // A dispatched chat tool is polled every five seconds during the recovery grace period.
                    $due->where('next_attempt_at', '<=', $stamp);
                    if ($pollTool) {
                        $due->orWhere(fn (Builder $poll): Builder => $poll->where('channel', 'chat')->where('state', 'reconcile')
                            ->whereExists($this->db->query('ai_tool_calls')
                                ->where('run_id', $runId)->where('state', 'dispatched')));
                    }
                })
                ->where(static function (Builder $candidate) use ($stamp): void {
                    $candidate->whereNull('lease_until')->orWhere('lease_until', '<=', $stamp);
                })
                ->update([
                    'state' => 'running',
                    'lease_token' => $leaseToken,
                    'lease_until' => $leaseUntil,
                    'updated_at' => $stamp,
                ]);

            return $updated === 1 ? $leaseToken : null;
        }, $context->tenantId);
    }

    public function renewLease(CallContext $context, string $runId, string $leaseToken, int $seconds = 75): bool
    {
        if (! $this->isLowerUuid($runId) || ! $this->isLowerUuid($leaseToken) || $seconds < 1) {
            return false;
        }

        return $this->db->transaction(function () use ($context, $runId, $leaseToken, $seconds): bool {
            $query = $this->scopedRunQuery($context)->where('run_id', $runId)
                ->where('lease_token', $leaseToken)->where('state', 'running')->where('cancel_requested', false);
            if ($this->db->driver() === 'pgsql' && (clone $query)->lockForUpdate()->first(['run_id']) === null) {
                return false;
            }
            $now = $this->db->clockNow($this->clock);
            $stamp = $this->db->utcTimestamp($now);

            return $query->where('lease_until', '>', $stamp)->update([
                'lease_until' => $this->db->utcTimestamp($now->modify("+{$seconds} seconds")),
                'updated_at' => $stamp,
            ]) === 1;
        }, $context->tenantId);
    }

    /**
     * @param  'queued'|'running'|'awaiting_approval'|'partially_applied'|'completed'|'rejected'|'reconcile'  $state
     */
    public function finishRun(CallContext $context, string $runId, string $leaseToken, string $state, int $recoveryDelay = 0): bool
    {
        if (! $this->isLowerUuid($runId) || ! $this->isLowerUuid($leaseToken)) {
            return false;
        }

        return $this->db->transaction(function () use ($context, $runId, $leaseToken, $state, $recoveryDelay): bool {
            $query = $this->scopedRunQuery($context)
                ->where('run_id', $runId)
                ->where('lease_token', $leaseToken);
            if ($this->db->driver() === 'pgsql' && (clone $query)->lockForUpdate()->first(['run_id']) === null) {
                return false;
            }

            $now = $this->db->clockNow($this->clock);
            $stamp = $this->db->utcTimestamp($now);

            $updated = $query
                ->where('lease_until', '>', $stamp)
                ->update([
                    'state' => $state,
                    'next_attempt_at' => $this->db->utcTimestamp($now->modify('+'.$recoveryDelay.' seconds')),
                    'lease_token' => null,
                    'lease_until' => null,
                    'updated_at' => $stamp,
                ]);

            return $updated === 1;
        }, $context->tenantId);
    }

    /** Called under the run lock. Returns null when no more calls are allowed. */
    public function incrementGenerationAttempts(CallContext $context, string $runId, int $maximum): ?int
    {
        $query = $this->scopedRunQuery($context)->where('run_id', $runId);
        $row = (clone $query)->lockForUpdate()->first(['generation_attempts']) ?? throw OfficeException::resourceUnavailable();
        $attempts = QueryRecord::int($row, 'generation_attempts');
        if ($attempts >= $maximum) {
            return null;
        }
        $query->increment('generation_attempts');

        return $attempts + 1;
    }

    /** Called in the tool settlement transaction under the chat run fence. */
    public function resetGenerationAttempts(CallContext $context, string $runId): void
    {
        $this->scopedRunQuery($context)->where('run_id', $runId)->update(['generation_attempts' => 0]);
    }

    public function releaseLease(CallContext $context, string $runId, string $leaseToken, string $nextState = 'reconcile', int $delay = 0): bool
    {
        if (! $this->isLowerUuid($runId) || ! $this->isLowerUuid($leaseToken)) {
            return false;
        }

        return $this->db->transaction(function () use ($context, $runId, $leaseToken, $nextState, $delay): bool {
            $now = $this->db->clockNow($this->clock);
            $stamp = $this->db->utcTimestamp($now);

            return $this->scopedRunQuery($context)
                ->where('run_id', $runId)
                ->where('lease_token', $leaseToken)
                ->update([
                    'state' => $nextState,
                    'next_attempt_at' => $this->db->utcTimestamp($now->modify('+'.$delay.' seconds')),
                    'lease_token' => null,
                    'lease_until' => null,
                    'updated_at' => $stamp,
                ]) === 1;
        }, $context->tenantId);
    }

    /** A replay must be resolved by its durable step before reserving a new action. */
    public function admitTool(CallContext $context, string $runId, OfficeOperation $operation, bool $delegated = false): void
    {
        if (! $delegated && ($context->attributes['office_run_id'] ?? null) === $runId) {
            // The grant authority charges the actual operation, including direct PHP and MCP callers.
            return;
        }
        if ($this->controls === null || in_array($operation, [OfficeOperation::Status, OfficeOperation::Verify], true)) {
            return;
        }
        $reason = $this->db->transaction(function () use ($context, $runId, $operation): ?string {
            $row = $this->scopedRunQuery($context)->where('run_id', $runId)->lockForUpdate()->first()
                ?? throw OfficeException::resourceUnavailable();

            return $this->controls->admitLocked($context, $row, $operation);
        }, $context->tenantId);
        if ($reason !== null) {
            throw OfficeException::limitExceeded($reason);
        }
    }

    public function remainingSeconds(CallContext $context, string $runId): ?int
    {
        return $this->db->transaction(function () use ($context, $runId): ?int {
            $row = $this->scopedRunQuery($context)->where('run_id', $runId)->first()
                ?? throw OfficeException::resourceUnavailable();

            return $this->controls?->remaining($row);
        }, $context->tenantId);
    }

    /** Check usage under the run lock without decrypting every tool result. */
    public function exceedsUsageBudgetInTransaction(CallContext $context, string $runId, HostProfile $profile): bool
    {
        if ($profile->maxTokens === null && $profile->maxCostMicros === null) {
            return false;
        }
        $usage = $this->db->query('ai_run_steps')
            ->whereIn('run_id', $this->scopedRunQuery($context)->where('run_id', $runId)->select('run_id'))
            ->selectRaw('COALESCE(SUM(input_tokens), 0) AS inputs, COALESCE(SUM(output_tokens), 0) AS outputs')
            ->first() ?? throw OfficeException::resourceUnavailable();

        return $profile->exceedsUsageBudget(QueryRecord::int($usage, 'inputs'), QueryRecord::int($usage, 'outputs'));
    }

    /** Called under the run lock. */
    public function stopBudgetInTransaction(CallContext $context, string $runId, string $reason): void
    {
        $row = $this->scopedRunQuery($context)->where('run_id', $runId)->lockForUpdate()->first()
            ?? throw OfficeException::resourceUnavailable();
        $this->controls?->stopLocked($row, $reason);
    }

    /**
     * Atomically look up or create a single durable commit step for (run_id, proposal_id) before calling the owner.
     * Repeated calls—including retries with a new provider toolCallId—return the exact existing step and command_id.
     */
    public function beginCommitStep(
        CallContext $context,
        string $runId,
        string $resourceId,
        string $proposalId,
        string $digest,
        string $initialCommandId,
        string $ownerKey = '',
        ?string $executorActionKey = null,
    ): OfficeRunStep {
        if (! $this->isLowerUuid($runId) || ! $this->isLowerUuid($proposalId)) {
            throw OfficeException::invalidInput('run_id and proposal_id must be valid UUIDs.');
        }

        $step = $this->db->transaction(function () use (
            $context,
            $runId,
            $resourceId,
            $proposalId,
            $digest,
            $initialCommandId,
            $ownerKey,
            $executorActionKey,
        ): OfficeRunStep|string {
            $runQuery = $this->scopedRunQuery($context)->where('run_id', $runId);
            if ($this->db->driver() === 'pgsql') {
                $runQuery->lockForUpdate();
            }
            $runRow = $runQuery->first();
            if ($runRow === null) {
                throw OfficeException::resourceUnavailable();
            }

            $existing = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('operation', OfficeOperation::Commit->value)
                ->where('proposal_id', $proposalId)
                ->first();

            if ($existing === null && $executorActionKey !== null && $executorActionKey !== '') {
                $existing = $this->findStepRowByActionKeyInTransaction($runId, $executorActionKey);
            }

            if ($existing !== null) {
                $hydrated = $this->hydrateStep($existing);
                $savedDigest = is_string($hydrated->resumeInput['digest'] ?? null)
                    ? $hydrated->resumeInput['digest']
                    : null;
                if (
                    $hydrated->operation !== OfficeOperation::Commit
                    || $hydrated->proposalId !== $proposalId
                    || $hydrated->resourceId !== $resourceId
                    || ($savedDigest !== null && ! hash_equals($savedDigest, $digest))
                ) {
                    throw new OfficeException(ErrorCode::IdempotencyConflict);
                }

                if ($executorActionKey !== null && $executorActionKey !== '') {
                    $aliases = $this->extractActionKeys($hydrated);
                    if (! in_array($executorActionKey, $aliases, true)) {
                        $other = $this->findStepByActionKeyInTransaction($runId, $executorActionKey);
                        if ($other !== null && $other->stepId !== $hydrated->stepId) {
                            throw new OfficeException(ErrorCode::IdempotencyConflict);
                        }

                        $aliases[] = $executorActionKey;
                        $resumePayload = $hydrated->resumeInput ?? [
                            'resource_id' => $resourceId,
                            'proposal_id' => $proposalId,
                            'digest' => $digest,
                            'command_id' => $hydrated->commandId ?? $initialCommandId,
                            'owner_key' => $ownerKey,
                        ];
                        $resumePayload['action_keys'] = $aliases;

                        $aad = $this->stepAad($runId, $hydrated->stepId);
                        $encResume = $this->cipher->encrypt($resumePayload, $aad);
                        $updates = [
                            'key_id' => $encResume['key_id'],
                            'encrypted_resume_input' => $this->db->binaryLiteral($encResume['ciphertext']),
                            'updated_at' => $this->db->utcTimestamp($this->clock->now()),
                        ];
                        if ($hydrated->executorActionKey === null) {
                            $updates['executor_action_key'] = $executorActionKey;
                        }
                        $rawCompact = QueryRecord::raw($existing, 'encrypted_compact_result');
                        if ($rawCompact !== null && $hydrated->compactResult !== null) {
                            $encCompact = $this->cipher->encrypt($hydrated->compactResult, $aad);
                            $updates['encrypted_compact_result'] = $this->db->binaryLiteral($encCompact['ciphertext']);
                        }

                        $this->db->query('ai_run_steps')
                            ->where('run_id', $runId)
                            ->where('step_id', $hydrated->stepId)
                            ->update($updates);

                        $reloaded = $this->db->query('ai_run_steps')
                            ->where('run_id', $runId)
                            ->where('step_id', $hydrated->stepId)
                            ->first();
                        if ($reloaded !== null) {
                            return $this->hydrateStep($reloaded);
                        }
                    }
                }

                return $hydrated;
            }

            $commandConflictInRun = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('operation', OfficeOperation::Commit->value)
                ->where('command_id', $initialCommandId)
                ->where('proposal_id', '!=', $proposalId)
                ->exists();
            if ($commandConflictInRun) {
                throw new OfficeException(ErrorCode::IdempotencyConflict);
            }

            $routeConflict = $this->db->query('ai_owner_routes')
                ->where('tenant_id', $context->tenantId)
                ->where('project_scope', $context->projectScope)
                ->where('effective_subject', $context->effectiveSubject)
                ->where('resource_id', $resourceId)
                ->where('command_id', $initialCommandId)
                ->where('proposal_id', '!=', $proposalId)
                ->exists();
            if ($routeConflict) {
                throw new OfficeException(ErrorCode::IdempotencyConflict);
            }

            $reason = $this->controls?->admitLocked($context, $runRow, OfficeOperation::Commit);
            if ($reason !== null) {
                return $reason;
            }
            $stepId = $this->nextStepIdInTransaction($runId);
            $now = $this->db->utcTimestamp($this->clock->now());
            $basis = $this->db->query('ai_proposals')
                ->where('tenant_id', $context->tenantId)->where('project_scope', $context->projectScope)
                ->where('effective_subject', $context->effectiveSubject)->where('resource_id', $resourceId)
                ->where('proposal_id', $proposalId)->first(['command_name', 'base_generation', 'base_position']);
            $resumePayload = [
                ...($basis === null ? [] : [
                    'command' => QueryRecord::str($basis, 'command_name'),
                    'expected_base' => [
                        'generation' => QueryRecord::int($basis, 'base_generation'),
                        'position' => QueryRecord::int($basis, 'base_position'),
                    ],
                ]),
                'resource_id' => $resourceId,
                'proposal_id' => $proposalId,
                'digest' => $digest,
                'command_id' => $initialCommandId,
                'owner_key' => $ownerKey,
                'action_keys' => $executorActionKey !== null && $executorActionKey !== '' ? [$executorActionKey] : [],
            ];
            $encrypted = $this->cipher->encrypt($resumePayload, $this->stepAad($runId, $stepId));

            $this->lockStepProposal($proposalId);
            $this->db->query('ai_run_steps')->insert([
                'run_id' => $runId,
                'step_id' => $stepId,
                'operation' => OfficeOperation::Commit->value,
                'resource_id' => $resourceId,
                'proposal_id' => $proposalId,
                'command_id' => $initialCommandId,
                'receipt_id' => null,
                'executor_action_key' => $executorActionKey,
                'state' => 'dispatched',
                'created_at' => $now,
                'updated_at' => $now,
                'key_id' => $encrypted['key_id'],
                'encrypted_resume_input' => $this->db->binaryLiteral($encrypted['ciphertext']),
                'encrypted_compact_result' => null,
            ]);

            $inserted = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('step_id', $stepId)
                ->first();
            if ($inserted === null) {
                throw new RuntimeException('Failed to read persisted Office commit step.');
            }

            return $this->hydrateStep($inserted);
        }, $context->tenantId);

        return is_string($step) ? throw OfficeException::limitExceeded($step) : $step;
    }

    /**
     * @param  'pending'|'dispatched'|'waiting'|'verified'|'failed'|'finished'  $state
     * @param  array<string, mixed>|null  $resumeInput
     * @param  array<string, mixed>|null  $compactResult
     */
    public function recordStep(
        CallContext $context,
        string $runId,
        OfficeOperation $operation,
        string $state,
        ?string $resourceId = null,
        ?string $proposalId = null,
        ?string $commandId = null,
        ?string $receiptId = null,
        ?string $executorActionKey = null,
        ?array $resumeInput = null,
        ?array $compactResult = null,
        ?string $safeError = null,
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?int $responseBytes = null,
        ?int $latencyMs = null,
    ): OfficeRunStep {
        if (! $this->isLowerUuid($runId)) {
            throw OfficeException::invalidInput('run_id must be a valid UUID.');
        }

        return $this->db->transaction(function () use (
            $context,
            $runId,
            $operation,
            $state,
            $resourceId,
            $proposalId,
            $commandId,
            $receiptId,
            $executorActionKey,
            $resumeInput,
            $compactResult,
            $safeError,
            $inputTokens,
            $outputTokens,
            $responseBytes,
            $latencyMs,
        ): OfficeRunStep {
            $runQuery = $this->scopedRunQuery($context)->where('run_id', $runId);
            if ($this->db->driver() === 'pgsql') {
                $runQuery->lockForUpdate();
            }
            if ($runQuery->first(['run_id']) === null) {
                throw OfficeException::resourceUnavailable();
            }

            $stepId = $this->nextStepIdInTransaction($runId);
            $now = $this->db->utcTimestamp($this->clock->now());

            $keyId = null;
            $encryptedResume = null;
            $encryptedCompact = null;
            if ($resumeInput !== null || $compactResult !== null) {
                $aad = $this->stepAad($runId, $stepId);
                if ($resumeInput !== null) {
                    $enc = $this->cipher->encrypt($resumeInput, $aad);
                    $keyId = $enc['key_id'];
                    $encryptedResume = $this->db->binaryLiteral($enc['ciphertext']);
                }
                if ($compactResult !== null) {
                    $enc = $this->cipher->encrypt($compactResult, $aad);
                    $keyId ??= $enc['key_id'];
                    $encryptedCompact = $this->db->binaryLiteral($enc['ciphertext']);
                }
            }

            $this->lockStepProposal($proposalId);
            $this->db->query('ai_run_steps')->insert([
                'run_id' => $runId,
                'step_id' => $stepId,
                'operation' => $operation->value,
                'resource_id' => $resourceId,
                'proposal_id' => $proposalId !== null && $this->isLowerUuid($proposalId) ? $proposalId : null,
                'command_id' => $commandId,
                'receipt_id' => $receiptId,
                'executor_action_key' => $executorActionKey,
                'state' => $state,
                ...($operation === OfficeOperation::Verify && $state === 'verified' ? $this->proof($compactResult, $receiptId) : []),
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'response_bytes' => $responseBytes,
                'latency_ms' => $latencyMs,
                'safe_error' => $safeError,
                'created_at' => $now,
                'updated_at' => $now,
                'key_id' => $keyId,
                'encrypted_resume_input' => $encryptedResume,
                'encrypted_compact_result' => $encryptedCompact,
            ]);

            $row = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('step_id', $stepId)
                ->first();
            if ($row === null) {
                throw new RuntimeException('Failed to read recorded Office run step.');
            }

            return $this->hydrateStep($row);
        }, $context->tenantId);
    }

    /**
     * @param  'pending'|'dispatched'|'waiting'|'verified'|'failed'|'finished'  $state
     * @param  array<string, mixed>|null  $compactResult
     * @param  array<string, mixed>|null  $resumeInput
     */
    public function updateStep(
        CallContext $context,
        string $runId,
        int $stepId,
        string $state,
        ?string $receiptId = null,
        ?array $compactResult = null,
        ?string $safeError = null,
        ?int $responseBytes = null,
        ?int $latencyMs = null,
        bool $clearSafeError = false,
        ?string $proposalId = null,
        ?array $resumeInput = null,
    ): OfficeRunStep {
        if (! $this->isLowerUuid($runId)) {
            throw OfficeException::invalidInput('run_id must be a valid UUID.');
        }

        return $this->db->transaction(function () use (
            $context,
            $runId,
            $stepId,
            $state,
            $receiptId,
            $compactResult,
            $safeError,
            $responseBytes,
            $latencyMs,
            $clearSafeError,
            $proposalId,
            $resumeInput,
        ): OfficeRunStep {
            if ($this->scopedRunQuery($context)->where('run_id', $runId)->first(['run_id']) === null) {
                throw OfficeException::resourceUnavailable();
            }

            $query = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('step_id', $stepId);
            if ($this->db->driver() === 'pgsql') {
                $query->lockForUpdate();
            }
            $row = $query->first();
            if ($row === null) {
                throw OfficeException::resourceUnavailable();
            }

            // Recheck the failed prepare under the step lock before replacing its replay data.
            if ($proposalId !== null || $resumeInput !== null) {
                if (QueryRecord::str($row, 'operation') !== OfficeOperation::Prepare->value) {
                    throw new OfficeException(ErrorCode::IdempotencyConflict);
                }
                if (QueryRecord::str($row, 'state') !== 'failed') {
                    return $this->hydrateStep($row);
                }
            }

            // A late timeout or duplicate worker must not erase a durable owner receipt.
            $accepted = QueryRecord::nullableString($row, 'receipt_id');
            if (QueryRecord::str($row, 'operation') === OfficeOperation::Commit->value
                && $accepted !== null && in_array(QueryRecord::str($row, 'state'), ['finished', 'verified'], true)) {
                if ($receiptId !== null && $receiptId !== $accepted) {
                    throw new OfficeException(ErrorCode::IdempotencyConflict);
                }
                if (! in_array($state, ['finished', 'verified'], true)) {
                    return $this->hydrateStep($row);
                }
            }

            $updates = [
                'state' => $state,
                'updated_at' => $this->db->utcTimestamp($this->clock->now()),
            ];
            if ($proposalId !== null) {
                $this->lockStepProposal($proposalId);
                $updates['proposal_id'] = $proposalId;
            }
            if ($receiptId !== null) {
                $updates['receipt_id'] = $receiptId;
            }
            if ($state === 'verified' && $compactResult !== null) {
                $verification = match (QueryRecord::str($row, 'operation')) {
                    OfficeOperation::Verify->value => $compactResult,
                    OfficeOperation::Commit->value => $compactResult['verification'] ?? null,
                    default => null,
                };
                if (is_array($verification)) {
                    $updates += $this->proof($verification, $receiptId ?? $accepted);
                }
            }
            if ($safeError !== null || $clearSafeError) {
                $updates['safe_error'] = $safeError;
            }
            if ($responseBytes !== null) {
                $updates['response_bytes'] = $responseBytes;
            }
            if ($latencyMs !== null) {
                $updates['latency_ms'] = $latencyMs;
            }

            if ($compactResult !== null || $resumeInput !== null) {
                $aad = $this->stepAad($runId, $stepId);
                $existingKeyId = QueryRecord::raw($row, 'key_id');
                if (is_string($existingKeyId) && $existingKeyId !== '') {
                    $existingCompactEnc = QueryRecord::raw($row, 'encrypted_compact_result');
                    if ($existingCompactEnc !== null && ($compactResult === null || ! array_key_exists('mcp_binding_v1', $compactResult))) {
                        $existingCompact = $this->cipher->decrypt($existingKeyId, $this->db->decodeBinary($existingCompactEnc), $aad);
                        if ($compactResult === null) {
                            $compactResult = $existingCompact;
                        } elseif (array_key_exists('mcp_binding_v1', $existingCompact)) {
                            $compactResult['mcp_binding_v1'] = $existingCompact['mcp_binding_v1'];
                        }
                    }
                    $existingResume = QueryRecord::raw($row, 'encrypted_resume_input');
                    if ($resumeInput === null && $existingResume !== null) {
                        $resumeInput = $this->cipher->decrypt($existingKeyId, $this->db->decodeBinary($existingResume), $aad);
                    }
                }

                // Both encrypted payloads share the row's key_id, including after key rotation.
                foreach (['encrypted_resume_input' => $resumeInput, 'encrypted_compact_result' => $compactResult] as $column => $payload) {
                    if ($payload !== null) {
                        $enc = $this->cipher->encrypt($payload, $aad);
                        $updates['key_id'] = $enc['key_id'];
                        $updates[$column] = $this->db->binaryLiteral($enc['ciphertext']);
                    }
                }
            }

            $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('step_id', $stepId)
                ->update($updates);

            $updated = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('step_id', $stepId)
                ->first();
            if ($updated === null) {
                throw new RuntimeException('Failed to reload Office run step.');
            }

            return $this->hydrateStep($updated);
        }, $context->tenantId);
    }

    public function findStep(CallContext $context, string $runId, int $stepId): ?OfficeRunStep
    {
        if (! $this->isLowerUuid($runId)) {
            return null;
        }

        return $this->db->transaction(function () use ($context, $runId, $stepId): ?OfficeRunStep {
            if ($this->scopedRunQuery($context)->where('run_id', $runId)->first(['run_id']) === null) {
                return null;
            }
            $row = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('step_id', $stepId)
                ->first();

            return $row === null ? null : $this->hydrateStep($row);
        }, $context->tenantId);
    }

    public function findCommitStepByProposal(CallContext $context, string $runId, string $proposalId): ?OfficeRunStep
    {
        if (! $this->isLowerUuid($runId) || ! $this->isLowerUuid($proposalId)) {
            return null;
        }

        return $this->db->transaction(function () use ($context, $runId, $proposalId): ?OfficeRunStep {
            if ($this->scopedRunQuery($context)->where('run_id', $runId)->first(['run_id']) === null) {
                return null;
            }
            $row = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->where('operation', OfficeOperation::Commit->value)
                ->where('proposal_id', $proposalId)
                ->first();

            return $row === null ? null : $this->hydrateStep($row);
        }, $context->tenantId);
    }

    public function findStepByActionKey(CallContext $context, string $runId, string $executorActionKey): ?OfficeRunStep
    {
        if (! $this->isLowerUuid($runId) || $executorActionKey === '') {
            return null;
        }

        return $this->db->transaction(function () use ($context, $runId, $executorActionKey): ?OfficeRunStep {
            if ($this->scopedRunQuery($context)->where('run_id', $runId)->first(['run_id']) === null) {
                return null;
            }

            return $this->findStepByActionKeyInTransaction($runId, $executorActionKey);
        }, $context->tenantId);
    }

    private function findStepByActionKeyInTransaction(string $runId, string $executorActionKey): ?OfficeRunStep
    {
        $row = $this->findStepRowByActionKeyInTransaction($runId, $executorActionKey);

        return $row === null ? null : $this->hydrateStep($row);
    }

    private function findStepRowByActionKeyInTransaction(string $runId, string $executorActionKey): ?object
    {
        $direct = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->where('executor_action_key', $executorActionKey)
            ->first();
        if ($direct !== null) {
            return $direct;
        }

        $candidates = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->whereNotNull('encrypted_resume_input')
            ->orderBy('step_id')
            ->get();
        foreach ($candidates as $candidate) {
            $hydrated = $this->hydrateStep($candidate);
            if (in_array($executorActionKey, $this->extractActionKeys($hydrated), true)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function extractActionKeys(OfficeRunStep $step): array
    {
        $keys = [];
        if ($step->executorActionKey !== null && $step->executorActionKey !== '') {
            $keys[] = $step->executorActionKey;
        }

        $rawAliases = $step->resumeInput['action_keys'] ?? null;
        if (is_array($rawAliases)) {
            foreach ($rawAliases as $alias) {
                if (is_string($alias) && $alias !== '' && ! in_array($alias, $keys, true)) {
                    $keys[] = $alias;
                }
            }
        }

        return $keys;
    }

    /**
     * @phpstan-impure
     *
     * @return list<OfficeRunStep>
     */
    public function listSteps(CallContext $context, string $runId): array
    {
        if (! $this->isLowerUuid($runId)) {
            return [];
        }

        return $this->db->transaction(function () use ($context, $runId): array {
            if ($this->scopedRunQuery($context)->where('run_id', $runId)->first(['run_id']) === null) {
                return [];
            }

            $rows = $this->db->query('ai_run_steps')
                ->where('run_id', $runId)
                ->orderBy('step_id')
                ->get();

            $steps = [];
            foreach ($rows as $row) {
                $steps[] = $this->hydrateStep($row);
            }

            return $steps;
        }, $context->tenantId);
    }

    private function scopedRunQuery(CallContext $context): Builder
    {
        return $this->db->query('ai_runs')->where([
            'tenant_id' => $context->tenantId,
            'project_scope' => $context->projectScope,
            'effective_subject' => $context->effectiveSubject,
        ]);
    }

    /**
     * @param  array<mixed>|null  $envelope
     * @return array{verified_at_commit?:true}
     */
    private function proof(?array $envelope, ?string $receipt): array
    {
        $result = $envelope['result'] ?? null;

        return $receipt !== null && ($envelope['ok'] ?? null) === true && is_array($result)
            && ($result['receipt_id'] ?? null) === $receipt && ($result['mode'] ?? null) === 'at_commit'
            && ($result['outcome'] ?? null) === 'passed' ? ['verified_at_commit' => true] : [];
    }

    private function nextStepIdInTransaction(string $runId): int
    {
        $max = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->max('step_id');

        if (is_int($max)) {
            return $max + 1;
        }
        if (is_string($max) && is_numeric($max)) {
            return ((int) $max) + 1;
        }

        return 1;
    }

    private function hydrateRun(CallContext $context, object $row): OfficeRun
    {
        return $this->hydrateRunRow($row, $context);
    }

    private function hydrateRunRow(object $row, ?CallContext $context = null, bool $includeInput = true): OfficeRun
    {
        $runId = QueryRecord::str($row, 'run_id');
        $tenantId = QueryRecord::str($row, 'tenant_id');
        $projectScope = QueryRecord::str($row, 'project_scope');
        $effectiveSubject = QueryRecord::str($row, 'effective_subject');
        $inputRow = $includeInput ? $this->db->query('ai_run_inputs')->where('run_id', $runId)->first() : null;
        $decodedInput = null;
        if ($inputRow !== null) {
            try {
                $decodedInput = $this->cipher->decrypt(
                    QueryRecord::str($inputRow, 'key_id'),
                    $this->db->decodeBinary(QueryRecord::raw($inputRow, 'encrypted_request')),
                    $context !== null
                        ? $this->inputAad($context, $runId)
                        : [$this->db->table('ai_run_inputs'), $tenantId, $projectScope, $effectiveSubject, $runId],
                );
            } catch (RuntimeException) {
                $decodedInput = null;
            }
        }

        $leaseToken = QueryRecord::raw($row, 'lease_token');
        $leaseUntil = $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'lease_until'));
        $createdAt = $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'created_at')) ?? $this->clock->now();
        $updatedAt = $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'updated_at')) ?? $createdAt;

        $rawContract = QueryRecord::raw($row, 'completion_contract');
        $rawCount = QueryRecord::raw($row, 'completion_target_count');
        $rawHash = QueryRecord::raw($row, 'completion_target_hash');
        $completion = RunCompletionContract::fromPersisted(
            is_string($rawContract) ? $rawContract : null,
            is_int($rawCount) ? $rawCount : (is_numeric($rawCount) ? (int) $rawCount : null),
            is_string($rawHash) ? $rawHash : null,
        );

        return new OfficeRun(
            runId: $runId,
            tenantId: $tenantId,
            projectScope: $projectScope,
            effectiveSubject: $effectiveSubject,
            channel: QueryRecord::str($row, 'channel'),
            sourceEventId: QueryRecord::str($row, 'source_event_id'),
            profileRevision: QueryRecord::str($row, 'profile_revision'),
            state: QueryRecord::str($row, 'state') === 'rejected' && QueryRecord::bool($row, 'cancel_requested')
                ? 'cancelled'
                : QueryRecord::str($row, 'state'),
            input: $decodedInput,
            leaseToken: is_string($leaseToken) ? $leaseToken : null,
            leaseUntil: $leaseUntil,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            completion: $completion,
            limitReason: $this->controls?->decode($row)['stopped'] ?? null,
        );
    }

    private function hydrateStep(object $row): OfficeRunStep
    {
        $runId = QueryRecord::str($row, 'run_id');
        $stepId = QueryRecord::int($row, 'step_id');
        $keyId = QueryRecord::raw($row, 'key_id');
        $aad = $this->stepAad($runId, $stepId);

        $resumeInput = null;
        $rawResume = QueryRecord::raw($row, 'encrypted_resume_input');
        if (is_string($keyId) && $keyId !== '' && $rawResume !== null) {
            try {
                $resumeInput = $this->cipher->decrypt($keyId, $this->db->decodeBinary($rawResume), $aad);
            } catch (RuntimeException) {
                $resumeInput = null;
            }
        }

        $compactResult = null;
        $rawCompact = QueryRecord::raw($row, 'encrypted_compact_result');
        if (is_string($keyId) && $keyId !== '' && $rawCompact !== null) {
            try {
                $compactResult = $this->cipher->decrypt($keyId, $this->db->decodeBinary($rawCompact), $aad);
            } catch (RuntimeException) {
                $compactResult = null;
            }
        }

        $resourceId = QueryRecord::raw($row, 'resource_id');
        $proposalId = QueryRecord::raw($row, 'proposal_id');
        $commandId = QueryRecord::raw($row, 'command_id');
        $receiptId = QueryRecord::raw($row, 'receipt_id');
        $actionKey = QueryRecord::raw($row, 'executor_action_key');
        $safeError = QueryRecord::raw($row, 'safe_error');

        return new OfficeRunStep(
            runId: $runId,
            stepId: $stepId,
            operation: OfficeOperation::from(QueryRecord::str($row, 'operation')),
            resourceId: is_string($resourceId) ? $resourceId : null,
            proposalId: is_string($proposalId) ? $proposalId : null,
            commandId: is_string($commandId) ? $commandId : null,
            receiptId: is_string($receiptId) ? $receiptId : null,
            executorActionKey: is_string($actionKey) ? $actionKey : null,
            state: QueryRecord::str($row, 'state'),
            inputTokens: $this->nullableInt(QueryRecord::raw($row, 'input_tokens')),
            outputTokens: $this->nullableInt(QueryRecord::raw($row, 'output_tokens')),
            responseBytes: $this->nullableInt(QueryRecord::raw($row, 'response_bytes')),
            latencyMs: $this->nullableInt(QueryRecord::raw($row, 'latency_ms')),
            safeError: is_string($safeError) ? $safeError : null,
            resumeInput: $resumeInput,
            compactResult: $compactResult,
            createdAt: $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'created_at')) ?? $this->clock->now(),
            updatedAt: $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'updated_at')) ?? $this->clock->now(),
        );
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    // Steps have no proposal FK. Take the same parent lock as a tool-call FK check
    // so ledger pruning waits for concurrent references before rechecking them.
    private function lockStepProposal(?string $proposalId): void
    {
        if ($this->db->driver() !== 'sqlite' && $proposalId !== null && $this->isLowerUuid($proposalId)) {
            $this->db->query('ai_proposals')->where('proposal_id', $proposalId)->sharedLock()->first(['proposal_id']);
        }
    }

    private function isLowerUuid(string $value): bool
    {
        return Str::isUuid($value) && $value === strtolower($value);
    }

    /** @return list<string> */
    private function inputAad(CallContext $context, string $runId): array
    {
        return [
            $this->db->table('ai_run_inputs'),
            $context->tenantId,
            $context->projectScope,
            $context->effectiveSubject,
            $runId,
        ];
    }

    /** @return list<string> */
    private function stepAad(string $runId, int $stepId): array
    {
        return [
            $this->db->table('ai_run_steps'),
            $runId,
            (string) $stepId,
        ];
    }

    /**
     * @param  list<string>  $proposalIds
     * @return array{
     *     commit: array<string, OfficeRunStep>,
     *     prepare: array<string, OfficeRunStep>,
     *     latest: array<string, OfficeRunStep>,
     *     run_states: array<string, string>,
     * }
     */
    public function findLatestStepsForProposalsInTransaction(CallContext $viewer, array $proposalIds): array
    {
        $commit = [];
        $prepare = [];
        $latest = [];
        $runStates = [];
        if ($proposalIds === []) {
            return ['commit' => $commit, 'prepare' => $prepare, 'latest' => $latest, 'run_states' => $runStates];
        }

        $runsTable = $this->db->table('ai_runs');
        $stepsTable = $this->db->table('ai_run_steps');
        foreach (array_chunk(array_values(array_unique($proposalIds)), 500) as $chunk) {
            $rows = $this->db->connection()->table($stepsTable.' as s')
                ->join($runsTable.' as r', 'r.run_id', '=', 's.run_id')
                ->where('r.tenant_id', $viewer->tenantId)
                ->where('r.project_scope', $viewer->projectScope)
                ->whereIn('s.proposal_id', $chunk)
                ->orderByDesc('s.step_id')
                ->select(['s.*', 'r.state as run_state'])
                ->get();

            foreach ($rows as $row) {
                $step = $this->hydrateStep($row);
                $pid = $step->proposalId;
                if ($pid === null || $pid === '') {
                    continue;
                }
                $runStates[$step->runId] ??= QueryRecord::str($row, 'run_state');
                $latest[$pid] ??= $step;
                if ($step->operation === OfficeOperation::Commit) {
                    $commit[$pid] ??= $step;
                } elseif ($step->operation === OfficeOperation::Prepare) {
                    $prepare[$pid] ??= $step;
                }
            }
        }

        return ['commit' => $commit, 'prepare' => $prepare, 'latest' => $latest, 'run_states' => $runStates];
    }

    /**
     * @param  list<string>  $runIds
     * @return array<string, list<OfficeRunStep>>
     */
    public function findVerifyStepsForRunsInTransaction(CallContext $viewer, array $runIds): array
    {
        $out = [];
        if ($runIds === []) {
            return $out;
        }

        $runsTable = $this->db->table('ai_runs');
        $stepsTable = $this->db->table('ai_run_steps');
        foreach (array_chunk(array_values(array_unique($runIds)), 500) as $chunk) {
            $rows = $this->db->connection()->table($stepsTable.' as s')
                ->join($runsTable.' as r', 'r.run_id', '=', 's.run_id')
                ->where('r.tenant_id', $viewer->tenantId)
                ->where('r.project_scope', $viewer->projectScope)
                ->whereIn('s.run_id', $chunk)
                ->where('s.operation', OfficeOperation::Verify->value)
                ->orderByDesc('s.step_id')
                ->select('s.*')
                ->get();

            foreach ($rows as $row) {
                $step = $this->hydrateStep($row);
                $out[$step->runId][] = $step;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $runIds
     * @return array<string, OfficeRun>
     */
    public function findByIdsInTransaction(CallContext $viewer, array $runIds, bool $includeInput = true): array
    {
        $out = [];
        if ($runIds === []) {
            return $out;
        }

        foreach (array_chunk(array_values(array_unique($runIds)), 500) as $chunk) {
            $rows = $this->db->query('ai_runs')
                ->where('tenant_id', $viewer->tenantId)
                ->where('project_scope', $viewer->projectScope)
                ->whereIn('run_id', $chunk)
                ->get();

            foreach ($rows as $row) {
                $run = $this->hydrateRunRow($row, includeInput: $includeInput);
                $out[$run->runId] = $run;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $runIds
     * @return array<string, list<OfficeRunStep>>
     */
    public function listStepsByRunIdsInTransaction(CallContext $viewer, array $runIds): array
    {
        $out = [];
        if ($runIds === []) {
            return $out;
        }

        $runsTable = $this->db->table('ai_runs');
        $stepsTable = $this->db->table('ai_run_steps');
        foreach (array_chunk(array_values(array_unique($runIds)), 500) as $chunk) {
            $rows = $this->db->connection()->table($stepsTable.' as s')
                ->join($runsTable.' as r', 'r.run_id', '=', 's.run_id')
                ->where('r.tenant_id', $viewer->tenantId)
                ->where('r.project_scope', $viewer->projectScope)
                ->whereIn('s.run_id', $chunk)
                ->orderBy('s.run_id')
                ->orderBy('s.step_id')
                ->select('s.*')
                ->get();

            foreach ($rows as $row) {
                $step = $this->hydrateStep($row);
                $out[$step->runId][] = $step;
            }
        }

        return $out;
    }

    public function findLocked(CallContext $context, string $runId): ?OfficeRun
    {
        if (! $this->isLowerUuid($runId)) {
            return null;
        }

        $query = $this->scopedRunQuery($context)->where('run_id', $runId);
        if ($this->db->driver() === 'pgsql') {
            $query->lockForUpdate();
        }
        $row = $query->first();

        return $row !== null ? $this->hydrateRun($context, $row) : null;
    }

    /**
     * Lock a bound MCP prepare step inside an active transaction on the Office DB connection.
     *
     * @return array{run: OfficeRun, step: OfficeRunStep, steps: list<OfficeRunStep>, expected_targets: list<array{resource_id: string, command: string}>}|null
     */
    public function lockPrepareStepInTransaction(CallContext $context, string $runId, int $stepId): ?array
    {
        if (! $this->isLowerUuid($runId) || $stepId < 1) {
            return null;
        }

        $runQuery = $this->scopedRunQuery($context)->where('run_id', $runId);
        if ($this->db->driver() === 'pgsql') {
            $runQuery->lockForUpdate();
        }
        $runRow = $runQuery->first();
        if ($runRow === null) {
            return null;
        }
        $run = $this->hydrateRunRow($runRow);

        $stepQuery = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->where('step_id', $stepId);
        if ($this->db->driver() === 'pgsql') {
            $stepQuery->lockForUpdate();
        }
        $stepRow = $stepQuery->first();
        if ($stepRow === null) {
            return null;
        }

        $allStepRows = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->orderBy('step_id')
            ->get();
        $steps = [];
        foreach ($allStepRows as $row) {
            $steps[] = $this->hydrateStep($row);
        }

        $rawTargets = $run->input['targets'] ?? [];
        $targets = [];
        if (is_array($rawTargets)) {
            foreach ($rawTargets as $item) {
                if (is_array($item) && is_string($item['resource_id'] ?? null) && is_string($item['command'] ?? null)) {
                    $targets[] = ['resource_id' => $item['resource_id'], 'command' => $item['command']];
                }
            }
        }

        return [
            'run' => $run,
            'step' => $this->hydrateStep($stepRow),
            'steps' => $steps,
            'expected_targets' => $targets,
        ];
    }

    /**
     * Assign proposal_id, mcp_binding_v1, and linked commit step inside an active transaction.
     *
     * @param  array<string, mixed>  $compactResult
     */
    public function finishBoundPrepareInTransaction(
        CallContext $context,
        string $runId,
        int $stepId,
        string $resourceId,
        string $proposalId,
        string $digest,
        string $ownerKey,
        string $bindingHash,
        string $responseJson,
        array $compactResult,
    ): OfficeRunStep {
        $this->lockStepProposal($proposalId);
        $stepQuery = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->where('step_id', $stepId);
        if ($this->db->driver() === 'pgsql') {
            $stepQuery->lockForUpdate();
        }
        $row = $stepQuery->first();
        if ($row === null) {
            throw OfficeException::resourceUnavailable();
        }

        $compactResult['mcp_binding_v1'] = [
            'hash' => $bindingHash,
            'response_json' => $responseJson,
        ];

        $existingKeyId = QueryRecord::raw($row, 'key_id');
        $enc = $this->cipher->encrypt($compactResult, $this->stepAad($runId, $stepId));
        $now = $this->db->utcTimestamp($this->clock->now());

        $updates = [
            'proposal_id' => $proposalId,
            'state' => 'waiting',
            'key_id' => $enc['key_id'],
            'encrypted_compact_result' => $this->db->binaryLiteral($enc['ciphertext']),
            'response_bytes' => strlen($responseJson),
            'updated_at' => $now,
        ];

        if (is_string($existingKeyId) && $existingKeyId !== '') {
            $existingResume = QueryRecord::raw($row, 'encrypted_resume_input');
            if ($existingResume !== null) {
                $decodedResume = $this->cipher->decrypt(
                    $existingKeyId,
                    $this->db->decodeBinary($existingResume),
                    $this->stepAad($runId, $stepId),
                );
                $reEnc = $this->cipher->encrypt($decodedResume, $this->stepAad($runId, $stepId));
                $updates['key_id'] = $reEnc['key_id'];
                $updates['encrypted_resume_input'] = $this->db->binaryLiteral($reEnc['ciphertext']);
                $enc2 = $this->cipher->encrypt($compactResult, $this->stepAad($runId, $stepId));
                if ($enc2['key_id'] === $reEnc['key_id']) {
                    $updates['encrypted_compact_result'] = $this->db->binaryLiteral($enc2['ciphertext']);
                }
            }
        }

        $affected = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->where('step_id', $stepId)
            ->whereNull('proposal_id')
            ->update($updates);
        if ($affected !== 1) {
            throw OfficeException::idempotencyConflict('Prepare step was already bound.');
        }

        $this->beginCommitStep(
            context: $context,
            runId: $runId,
            resourceId: $resourceId,
            proposalId: $proposalId,
            digest: $digest,
            initialCommandId: 'cmd-'.Str::uuid7(),
            ownerKey: $ownerKey,
        );

        $updated = $this->db->query('ai_run_steps')
            ->where('run_id', $runId)
            ->where('step_id', $stepId)
            ->first();
        if ($updated === null) {
            throw OfficeException::resourceUnavailable();
        }

        return $this->hydrateStep($updated);
    }
}

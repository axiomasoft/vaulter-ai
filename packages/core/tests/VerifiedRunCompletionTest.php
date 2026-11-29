<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRunStep;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\RunCompletionContract;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\RunStateReducer;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

test('RunStateReducer enforces require_verified@1 across all 9 completion vectors and cleared input', function (): void {
    $fixturePath = __DIR__.'/Fixtures/completion-cases.json';
    $data = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
    $targets = $data['target_ids'];
    $contract = RunCompletionContract::requireVerified($targets);
    $reducer = new RunStateReducer;
    $now = new DateTimeImmutable('2026-11-29T12:00:00Z');

    foreach ($data['cases'] as $case) {
        $steps = [];
        $stepId = 1;
        foreach ($case['resources'] as $idx => $token) {
            if ($token === 'missing') {
                continue;
            }
            $rid = $targets[$idx];
            $pid = 'p-'.$idx;
            $cid = 'c-'.$idx;
            $recId = 'r-'.$idx;
            $marker = ['generation' => 1, 'position' => $idx + 1];

            $steps[] = new OfficeRunStep(
                'run-1', $stepId++, OfficeOperation::Prepare, $rid, $pid, null, null, null, 'finished',
                null, null, null, null, null, null,
                ['version' => 1, 'operation' => 'office.prepare', 'ok' => true, 'result' => ['approval' => 'human', 'proposal_id' => $pid]],
                $now, $now,
            );

            if ($token === 'awaiting_approval') {
                $steps[] = new OfficeRunStep(
                    'run-1', $stepId++, OfficeOperation::Commit, $rid, $pid, $cid, null, null, 'waiting',
                    null, null, null, null, 'approval_required', null,
                    ['version' => 1, 'operation' => 'office.commit', 'ok' => false, 'error' => ['code' => 'approval_required', 'retryable' => false, 'next_action' => 'await_approval']],
                    $now, $now,
                );

                continue;
            }

            if ($token === 'conflict') {
                $steps[] = new OfficeRunStep(
                    'run-1', $stepId++, OfficeOperation::Commit, $rid, $pid, $cid, null, null, 'failed',
                    null, null, null, null, 'precondition_failed', null,
                    ['version' => 1, 'operation' => 'office.commit', 'ok' => false, 'error' => ['code' => 'precondition_failed', 'retryable' => false, 'next_action' => 'reread']],
                    $now, $now,
                );

                continue;
            }

            $steps[] = new OfficeRunStep(
                'run-1', $stepId++, OfficeOperation::Commit, $rid, $pid, $cid, $recId, null, 'finished',
                null, null, null, null, null, null,
                ['version' => 1, 'operation' => 'office.commit', 'ok' => true, 'result' => ['state' => 'committed', 'command_id' => $cid, 'receipt_id' => $recId, 'marker' => $marker]],
                $now, $now,
            );

            if ($token === 'passed') {
                $steps[] = new OfficeRunStep(
                    'run-1', $stepId++, OfficeOperation::Verify, $rid, $pid, null, $recId, null, 'verified',
                    null, null, null, null, null, null,
                    ['version' => 1, 'operation' => 'office.verify', 'ok' => true, 'result' => ['receipt_id' => $recId, 'mode' => 'at_commit', 'outcome' => 'passed', 'marker' => $marker, 'checks' => []]],
                    $now, $now,
                );
            } elseif ($token === 'current_only') {
                $steps[] = new OfficeRunStep(
                    'run-1', $stepId++, OfficeOperation::Verify, $rid, $pid, null, $recId, null, 'verified',
                    null, null, null, null, null, null,
                    ['version' => 1, 'operation' => 'office.verify', 'ok' => true, 'result' => ['receipt_id' => $recId, 'mode' => 'current', 'outcome' => 'passed', 'marker' => $marker, 'checks' => []]],
                    $now, $now,
                );
            } elseif ($token === 'foreign_receipt') {
                $steps[] = new OfficeRunStep(
                    'run-1', $stepId++, OfficeOperation::Verify, $rid, $pid, null, 'r-foreign', null, 'verified',
                    null, null, null, null, null, null,
                    ['version' => 1, 'operation' => 'office.verify', 'ok' => true, 'result' => ['receipt_id' => 'r-foreign', 'mode' => 'at_commit', 'outcome' => 'passed', 'marker' => $marker, 'checks' => []]],
                    $now, $now,
                );
            }
        }

        expect($reducer->reduce($steps, expectedResources: $targets, completion: $contract))->toBe($case['strict'], $case['id'])
            ->and($reducer->reduce($steps, expectedResources: [], completion: $contract))->toBe($case['strict'], $case['id'].' (cleared)');
    }
});

test('Runs persists require_verified@1, rejects contract mismatch, and replays T05-T09 + GET /office/runs/{id}', function (): void {
    $timeline = json_decode(
        (string) file_get_contents(__DIR__.'/Fixtures/attempt-timeline.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $contractSpec = $timeline['completion'];
    $targets = $contractSpec['target_ids'];

    $directory = new InMemoryResourceDirectory;
    $directory->put('61', 'default', 'user/1', new ResourceEntry($targets[0], ResourceType::Sheet, 'Book 17', 'sheets'), ['view', 'edit']);
    $directory->put('61', 'default', 'user/1', new ResourceEntry($targets[1], ResourceType::Text, 'Contract 17', 'documents'), ['view', 'edit']);
    app()->instance(ResourceDirectory::class, $directory);

    $ctx = new CallContext('61', 'default', 'user/1', 'default', '1');
    app()->instance(CallContextResolver::class, new class($ctx) implements CallContextResolver
    {
        public function __construct(private readonly CallContext $ctx) {}

        public function resolve(Request $request): ?CallContext
        {
            return $this->ctx;
        }
    });

    /** @var Runs $runs */
    $runs = $this->app->make(Runs::class);
    $run = $runs->createOrFind(
        $ctx,
        'office-pilot',
        'weekly-timeline-1',
        '1',
        ['prompt' => 'Timeline', 'draft_items' => [['resource_id' => $targets[0]], ['resource_id' => $targets[1]]]],
        completionContract: RunCompletionContract::REQUIRE_VERIFIED_V1,
        expectedResourceIds: $targets,
    );

    expect($run->completion?->name)->toBe(RunCompletionContract::REQUIRE_VERIFIED_V1)
        ->and($run->completion?->targetCount)->toBe($contractSpec['target_count'])
        ->and($run->completion?->targetHash)->toBe($contractSpec['target_hash']);

    // Mismatched contract on same channel + sourceEventId -> idempotency_conflict.
    try {
        $runs->createOrFind($ctx, 'office-pilot', 'weekly-timeline-1', '1', [], completionContract: RunCompletionContract::LEGACY);
        $this->fail('Expected idempotency_conflict.');
    } catch (OfficeException $e) {
        expect($e->errorCode)->toBe(ErrorCode::IdempotencyConflict);
    }

    /** @var OfficeDatabase $db */
    $db = $this->app->make(OfficeDatabase::class);
    /** @var PayloadCipher $cipher */
    $cipher = $this->app->make(PayloadCipher::class);
    $reducer = new RunStateReducer;
    $nowStr = $db->utcTimestamp(new DateTimeImmutable('2026-11-29T12:00:00Z'));

    $stepsByStepId = [];
    foreach ($timeline['steps'] as $row) {
        $stepsByStepId[$row['step_id']] = $row;
    }

    $insertedThrough = 0;
    foreach ($timeline['checkpoints'] as $cp) {
        for ($sid = $insertedThrough + 1; $sid <= $cp['through_step_id']; $sid++) {
            $row = $stepsByStepId[$sid];
            $op = OfficeOperation::from('office.'.$row['operation']);
            $proposalUuid = is_string($row['proposal_id'] ?? null)
                ? sprintf('00000000-0000-4000-8000-%012x', crc32($row['proposal_id']))
                : null;
            $result = match ($op) {
                OfficeOperation::Prepare => ['approval' => 'human', 'proposal_id' => $proposalUuid],
                OfficeOperation::Commit => isset($row['error']) ? [] : [
                    'state' => 'committed',
                    'command_id' => $row['command_id'],
                    'receipt_id' => $row['receipt_id'],
                    'marker' => $row['marker'],
                ],
                OfficeOperation::Verify => [
                    'receipt_id' => $row['receipt_id'],
                    'marker' => $row['marker'],
                    'mode' => $row['mode'],
                    'outcome' => $row['outcome'],
                    'checks' => [],
                ],
                default => throw new RuntimeException('Unexpected operation'),
            };
            $compact = ['version' => 1, 'operation' => $op->value, 'ok' => ! isset($row['error'])];
            if (isset($row['error'])) {
                $compact['error'] = ['code' => $row['error'], 'retryable' => false, 'next_action' => 'reread'];
            } else {
                $compact['result'] = $result;
            }
            $aad = [$db->table('ai_run_steps'), $run->runId, (string) $sid];
            $enc = $cipher->encrypt($compact, $aad);
            $db->query('ai_run_steps')->insert([
                'run_id' => $run->runId,
                'step_id' => $sid,
                'operation' => $op->value,
                'resource_id' => $row['resource_id'],
                'proposal_id' => $proposalUuid,
                'command_id' => $row['command_id'] ?? null,
                'receipt_id' => $row['receipt_id'] ?? null,
                'executor_action_key' => null,
                'state' => $row['state'],
                'input_tokens' => null,
                'output_tokens' => null,
                'response_bytes' => 128,
                'latency_ms' => 1,
                'safe_error' => $row['error'] ?? null,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
                'key_id' => $enc['key_id'],
                'encrypted_resume_input' => null,
                'encrypted_compact_result' => $db->binaryLiteral($enc['ciphertext']),
            ]);
        }
        $insertedThrough = $cp['through_step_id'];

        $hydratedSteps = $runs->listSteps($ctx, $run->runId);
        $state = $reducer->reduce($hydratedSteps, expectedResources: $targets, completion: $run->completion);
        $db->query('ai_runs')->where('run_id', $run->runId)->update(['state' => $state]);

        expect($state)->toBe($cp['strict'], $cp['case']);

        $http = $this->getJson('/office/runs/'.$run->runId)->assertOk();
        expect($http->json('data.run_id'))->toBe($run->runId)
            ->and($http->json('data.state'))->toBe($cp['strict'], $cp['case'].' (GET state)');
    }

    // Delete ai_run_inputs (simulating TTL expiry) and re-verify strict reducer and GET /office/runs/{id} still yield completed.
    DB::table('v_ai_run_inputs')->where('run_id', $run->runId)->delete();
    $afterClear = $runs->find($ctx, $run->runId);
    expect($afterClear?->input)->toBeNull()
        ->and($reducer->reduce($runs->listSteps($ctx, $run->runId), expectedResources: [], completion: $afterClear?->completion))
        ->toBe('completed');
    $this->getJson('/office/runs/'.$run->runId)
        ->assertOk()
        ->assertJsonPath('data.state', 'completed');

    // Revoking view on one resource prevents completed from being returned.
    $directory->revoke('61', 'default', 'user/1', $targets[0]);
    $afterRevoke = $this->getJson('/office/runs/'.$run->runId)->assertOk();
    expect($afterRevoke->json('data.state'))->not->toBe('completed');
});

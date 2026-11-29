<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\ManualPrepare;
use Vaulter\Ai\Core\Workspace\ExternalDraftRun;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

test('ExternalDraftRun reserve, bound prepare replay, different hash conflict, automatic rollback, and retryTarget work cleanly', function (): void {
    $fix = new McpTestFixture($this->app);
    $id = $fix->office->node->id;

    /** @var ExternalDraftRun $externalRuns */
    $externalRuns = $this->app->make(ExternalDraftRun::class);
    $reserved = $externalRuns->reserve($fix->office->context, 'mcp-evt-1', [
        ['resource_id' => $id, 'command' => 'text.replace_exact@1'],
    ]);
    $runId = $reserved['run_id'];
    $stepId = $reserved['steps'][0]['step_id'];

    // Idempotent reserve returns same run_id & step_id
    $reservedAgain = $externalRuns->reserve($fix->office->context, 'mcp-evt-1', [
        ['resource_id' => $id, 'command' => 'text.replace_exact@1'],
    ]);
    expect($reservedAgain['run_id'])->toBe($runId)
        ->and($reservedAgain['steps'][0]['step_id'])->toBe($stepId);

    $readToken = (string) mcpCallTool($this, 'office_read', [
        'resource_id' => $id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])->json('result.structuredContent.result.read_token');

    $boundMeta = ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $stepId]];

    // First bound prepare succeeds and binds proposal_id + linked commit step
    $p1 = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], extraMeta: $boundMeta)->assertOk();
    expect($p1->json('result.isError'))->toBeFalse();
    $proposalId = (string) $p1->json('result.structuredContent.result.proposal_id');
    $digest = (string) $p1->json('result.structuredContent.result.digest');

    // Replay with identical input returns exact same proposal_id & digest
    $p1Replay = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], extraMeta: $boundMeta)->assertOk();
    expect($p1Replay->json('result.structuredContent.result.proposal_id'))->toBe($proposalId)
        ->and($p1Replay->json('result.structuredContent.result.digest'))->toBe($digest);

    // Replay with different input -> idempotency_conflict/stop
    $p1Conflict = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '99'],
    ], extraMeta: $boundMeta)->assertOk();
    expect($p1Conflict->json('result.isError'))->toBeTrue()
        ->and($p1Conflict->json('result.structuredContent.error.code'))->toBe('idempotency_conflict')
        ->and($p1Conflict->json('result.structuredContent.error.next_action'))->toBe('stop');

    // Reject proposal -> retryTarget allocates attempt 2 step
    /** @var OfficeWorkspaceService $ws */
    $ws = $this->app->make(OfficeWorkspaceService::class);
    $ws->decideProposal($fix->office->context, $proposalId, $digest, false);

    $retried = $externalRuns->retryTarget($fix->office->context, $runId, $stepId);
    expect($retried['steps'][0]['attempt'])->toBe(2)
        ->and($retried['steps'][0]['step_id'])->not->toBe($stepId);

    // Idempotent retryTarget returns same successor
    $retriedAgain = $externalRuns->retryTarget($fix->office->context, $runId, $stepId);
    expect($retriedAgain['steps'][0]['step_id'])->toBe($retried['steps'][0]['step_id']);

    // Unbound prepare with automatic approval profile rolls back and returns unsupported_content/stop
    Config::set('vaulter-ai.profiles.documents.approval', 'automatic');
    $autoRes = $this->app->make(ManualPrepare::class)->persist(
        $fix->office->context,
        new OfficeRequest(1, OfficeOperation::Prepare, (object) [
            'resource_id' => $id,
            'command' => 'text.replace_exact@1',
            'read_token' => $readToken,
            'arguments' => (object) ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
        ]),
    );
    expect($autoRes->ok)->toBeFalse()
        ->and($autoRes->errorCode?->value)->toBe('unsupported_content')
        ->and(DB::table('v_ai_proposals')->where('resource_id', $id)->count())->toBe(1);

    // Owner OfficeException during stage() (e.g. invalid read_token) returns HTTP 200 isError=true owner envelope, not 400 -32602
    Config::set('vaulter-ai.profiles.documents.approval', 'human');
    $badToken = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => 'rt_invalid_token_value',
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ])->assertOk();
    expect($badToken->json('result.isError'))->toBeTrue()
        ->and($badToken->json('result.structuredContent.ok'))->toBeFalse()
        ->and($badToken->json('result.structuredContent.error.code'))->toBe('read_token_expired');

    // Reserve with different manifest for same source_event_id throws OfficeException::idempotencyConflict
    expect(fn () => $externalRuns->reserve($fix->office->context, 'mcp-evt-1', [
        ['resource_id' => $id, 'command' => 'text.insert_block@1'],
    ]))->toThrow(OfficeException::class);

    // Expired pending proposal -> bound prepare returns proposal_expired and retryTarget allocates attempt 3
    $step2Id = $retried['steps'][0]['step_id'];
    $p2 = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '31'],
    ], extraMeta: ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $step2Id]])->assertOk();
    $p2Id = (string) $p2->json('result.structuredContent.result.proposal_id');
    DB::table('v_ai_proposals')->where('proposal_id', $p2Id)->update([
        'created_at' => '1999-12-31 00:00:00+00',
        'expires_at' => '2000-01-01 00:00:00+00',
    ]);

    $p2Expired = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '31'],
    ], extraMeta: ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $step2Id]])->assertOk();
    expect($p2Expired->json('result.isError'))->toBeTrue()
        ->and($p2Expired->json('result.structuredContent.error.code'))->toBe('proposal_expired');

    $retriedExpired = $externalRuns->retryTarget($fix->office->context, $runId, $step2Id);
    expect($retriedExpired['steps'][0]['attempt'])->toBe(3);
});

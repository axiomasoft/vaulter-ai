<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Core\Workspace\ExternalDraftRun;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;

uses(OfficeTestCase::class);

test('MCP bound draft journey: 0 writes before B approval, 1 write after approval, status + verify(at_commit) completes run', function (): void {
    $fix = new McpTestFixture($this->app);
    $id = $fix->office->node->id;

    /** @var ExternalDraftRun $externalRuns */
    $externalRuns = $this->app->make(ExternalDraftRun::class);
    $reserved = $externalRuns->reserve($fix->office->context, 'mcp-journey-1', [
        ['resource_id' => $id, 'command' => 'text.replace_exact@1'],
    ]);
    $runId = $reserved['run_id'];
    $stepId = $reserved['steps'][0]['step_id'];

    $readToken = (string) mcpCallTool($this, 'office_read', [
        'resource_id' => $id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])->json('result.structuredContent.result.read_token');

    $prep = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], extraMeta: ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $stepId]])->assertOk();

    $proposalId = (string) $prep->json('result.structuredContent.result.proposal_id');
    $digest = (string) $prep->json('result.structuredContent.result.digest');

    // Before B's decision -> 0 owner writes
    expect(DB::table('v_ai_text_commands')->where('resource_id', $id)->count())->toBe(0);

    // B approves -> owner commits once
    /** @var OfficeWorkspaceService $ws */
    $ws = $this->app->make(OfficeWorkspaceService::class);
    $ws->decideProposal($fix->office->context, $proposalId, $digest, true);
    expect(DB::table('v_ai_text_commands')->where('resource_id', $id)->count())->toBe(1);

    // Poll workspace_proposal_status -> command_id + receipt_id
    $status = mcpCallTool($this, 'workspace_proposal_status', ['proposal_id' => $proposalId])->assertOk();
    $commandId = (string) $status->json('result.structuredContent.result.command_id');
    $receiptId = (string) $status->json('result.structuredContent.result.receipt_id');
    expect($commandId)->not->toBe('')
        ->and($receiptId)->not->toBe('');

    // office_status confirms committed + receipt_id
    $officeStatus = mcpCallTool($this, 'office_status', [
        'resource_id' => $id,
        'command_id' => $commandId,
    ])->assertOk();
    expect($officeStatus->json('result.structuredContent.result.state'))->toBe('committed')
        ->and($officeStatus->json('result.structuredContent.result.receipt_id'))->toBe($receiptId);

    // office_verify(at_commit) -> passed and run reaches completed
    $verify = mcpCallTool($this, 'office_verify', [
        'resource_id' => $id,
        'receipt_id' => $receiptId,
        'mode' => 'at_commit',
    ])->assertOk();
    expect($verify->json('result.structuredContent.result.outcome'))->toBe('passed');

    $runRow = DB::table('v_ai_runs')->where('run_id', $runId)->first();
    expect($runRow?->state)->toBe('completed');
});

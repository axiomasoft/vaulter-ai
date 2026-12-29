<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

test('workspace_proposal_status tracks pending -> approved -> committed, rejected, and hides foreign proposals', function (): void {
    $fix = new McpTestFixture($this->app);
    $id = $fix->office->node->id;

    $readRes = mcpCallTool($this, 'office_read', [
        'resource_id' => $id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])->assertOk();
    $readToken = (string) $readRes->json('result.structuredContent.result.read_token');

    $prepRes = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => $readToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ])->assertOk();
    $proposalId = (string) $prepRes->json('result.structuredContent.result.proposal_id');
    $digest = (string) $prepRes->json('result.structuredContent.result.digest');
    $expectedUrl = route('vaulter-ai.workspace.proposals.show', ['id' => $proposalId]);
    expect($prepRes->json('result.isError'))->toBeFalse()
        ->and($prepRes->json('result.content.0.text'))->toContain($expectedUrl);

    // Pending -> command_id=null, receipt_id=null
    $pending = mcpCallTool($this, 'workspace_proposal_status', ['proposal_id' => $proposalId])->assertOk();
    expect($pending->json('result.isError'))->toBeFalse()
        ->and($pending->json('result.structuredContent.result.human_status'))->toBe('pending')
        ->and($pending->json('result.structuredContent.result.command_id'))->toBeNull()
        ->and($pending->json('result.structuredContent.result.receipt_id'))->toBeNull();

    // Foreign/unknown proposal -> same resource_unavailable
    $unknown = mcpCallTool($this, 'workspace_proposal_status', ['proposal_id' => '00000000-0000-0000-0000-000000000000'])->assertOk();
    expect($unknown->json('result.isError'))->toBeTrue()
        ->and($unknown->json('result.structuredContent.error.code'))->toBe('resource_unavailable');

    // Approve by B -> committed (sync queue) -> command_id & receipt_id exposed
    /** @var OfficeWorkspaceService $ws */
    $ws = $this->app->make(OfficeWorkspaceService::class);
    $ws->decideProposal($fix->office->context, $proposalId, $digest, true);

    $committed = mcpCallTool($this, 'workspace_proposal_status', ['proposal_id' => $proposalId])->assertOk();
    expect($committed->json('result.isError'))->toBeFalse()
        ->and($committed->json('result.structuredContent.result.human_status'))->toBe('approved')
        ->and($committed->json('result.structuredContent.result.owner_status'))->toBe('committed')
        ->and($committed->json('result.structuredContent.result.command_id'))->not->toBeNull()
        ->and($committed->json('result.structuredContent.result.receipt_id'))->not->toBeNull();

    // Rejected proposal hides command_id & receipt_id
    $readRes2 = mcpCallTool($this, 'office_read', [
        'resource_id' => $id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])->assertOk();
    $prep2 = mcpCallTool($this, 'office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => (string) $readRes2->json('result.structuredContent.result.read_token'),
        'arguments' => ['block_id' => 'p42', 'expected' => '30', 'replacement' => '45'],
    ])->assertOk();
    $prop2 = (string) $prep2->json('result.structuredContent.result.proposal_id');
    $dig2 = (string) $prep2->json('result.structuredContent.result.digest');
    $ws->decideProposal($fix->office->context, $prop2, $dig2, false);

    $rejected = mcpCallTool($this, 'workspace_proposal_status', ['proposal_id' => $prop2])->assertOk();
    expect($rejected->json('result.structuredContent.result.human_status'))->toBe('rejected')
        ->and($rejected->json('result.structuredContent.result.command_id'))->toBeNull()
        ->and($rejected->json('result.structuredContent.result.receipt_id'))->toBeNull();
});

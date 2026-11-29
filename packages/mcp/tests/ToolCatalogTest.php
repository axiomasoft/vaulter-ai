<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;

uses(OfficeTestCase::class);

test('ToolCatalog returns 3 read tools for C and 7 draft tools for A, hides office_commit, and rejects invalid/wrapper args', function (): void {
    $fix = new McpTestFixture($this->app);

    $listBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass]],
    ], JSON_THROW_ON_ERROR);

    // Reader C (office.read only) -> 3 tools
    $cRes = mcpPost($this, $listBody, ['Mcp-Method' => 'tools/list'], token: 'tok-c');
    $cRes->assertOk();
    expect(array_column($cRes->json('result.tools'), 'name'))->toBe([
        'office_describe',
        'office_read',
        'office_search',
    ]);

    // Author A (office.read + office.draft) -> 7 tools
    $aRes = mcpPost($this, $listBody, ['Mcp-Method' => 'tools/list'], token: 'tok-a');
    $aRes->assertOk();
    expect(array_column($aRes->json('result.tools'), 'name'))->toBe([
        'office_describe',
        'office_prepare',
        'office_read',
        'office_search',
        'office_status',
        'office_verify',
        'workspace_proposal_status',
    ]);

    // Hidden office_commit -> 400 -32602
    $commitCall = json_encode([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => [
            'name' => 'office_commit',
            'arguments' => ['resource_id' => $fix->office->node->id, 'proposal_id' => '00000000-0000-0000-0000-000000000000', 'digest' => str_repeat('a', 64)],
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass],
        ],
    ], JSON_THROW_ON_ERROR);
    $commitRes = mcpPost($this, $commitCall, ['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'office_commit'], token: 'tok-a');
    $commitRes->assertStatus(400);
    expect($commitRes->json('error.code'))->toBe(-32602);

    // Wrapper version/operation/input -> isError: true with invalid_input/stop
    $wrapperCall = json_encode([
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => [
            'name' => 'office_read',
            'arguments' => ['version' => 1, 'operation' => 'office.read', 'input' => ['resource_id' => $fix->office->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']]],
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass],
        ],
    ], JSON_THROW_ON_ERROR);
    $wrapRes = mcpPost($this, $wrapperCall, ['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'office_read'], token: 'tok-a');
    $wrapRes->assertOk();
    expect($wrapRes->json('result.isError'))->toBeTrue()
        ->and($wrapRes->json('result.structuredContent.error.code'))->toBe('invalid_input')
        ->and($wrapRes->json('result.structuredContent.error.next_action'))->toBe('stop');
});

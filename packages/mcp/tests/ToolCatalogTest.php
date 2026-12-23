<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;
use Vaulter\Ai\Mcp\ToolCatalog;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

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

test('ToolCatalog includes feature-patched definitions in outputSchema alongside inputSchema', function (): void {
    $fix = new McpTestFixture($this->app);
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets_mcp', [
        'executor' => 'agentools',
        'commands' => ['text.replace_exact@1', 'sheet.fill_formula@1', 'sheet.fill_formula@2'],
        'additional_read_selectors' => ['sheet_range'],
        'approval' => 'human',
        'revision' => 'rev-sheets-1',
    ]);
    $sheetCtx = new CallContext(
        $fix->office->context->tenantId,
        $fix->office->context->projectScope,
        $fix->office->context->effectiveSubject,
        profile: 'sheets_mcp',
        driveId: $fix->office->context->driveId,
        actor: $fix->office->actor,
    );
    $fix->registerPrincipal('tok-sheets', 'grant-sheets', $sheetCtx, ['office.read', 'office.draft'], 'user-sheets');

    $listBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 10,
        'method' => 'tools/list',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass]],
    ], JSON_THROW_ON_ERROR);

    $res = mcpPost($this, $listBody, ['Mcp-Method' => 'tools/list'], token: 'tok-sheets');
    $res->assertOk();

    $byName = [];
    foreach ($res->json('result.tools') as $tool) {
        $byName[$tool['name']] = $tool;
    }

    expect($byName)->toHaveKeys(['office_describe', 'office_read', 'office_prepare'])
        ->and($byName['office_read']['inputSchema']['$defs'] ?? [])->toHaveKey('sheetRangeSelector')
        ->and($byName['office_read']['outputSchema']['$defs'] ?? [])->toHaveKeys(['sheetRangeData', 'rangeCell'])
        ->and($byName['office_prepare']['inputSchema']['$defs'] ?? [])->toHaveKey('formulaAddExpression')
        ->and(json_encode($byName['office_describe']['outputSchema'], JSON_THROW_ON_ERROR))
        ->toContain('sheet.fill_formula@2')
        ->toContain('formula_and_values');
});

test('ToolCatalog and CallTool expose search_citations and text.add_comment@1 schemas and execute comment prepare', function (): void {
    $fix = new McpTestFixture($this->app);
    Config::set('vaulter-ai.profiles.citations_mcp', [
        'executor' => 'agentools',
        'commands' => ['text.replace_exact@1', 'text.add_comment@1'],
        'additional_read_selectors' => ['search_citations'],
        'approval' => 'human',
        'revision' => 'rev-citations-1',
    ]);
    $ctx = new CallContext(
        $fix->office->context->tenantId,
        $fix->office->context->projectScope,
        $fix->office->context->effectiveSubject,
        profile: 'citations_mcp',
        driveId: $fix->office->context->driveId,
        actor: $fix->office->actor,
    );
    $fix->registerPrincipal('tok-cite', 'grant-cite', $ctx, ['office.read', 'office.draft'], 'user-cite');

    $listRes = mcpPost($this, json_encode([
        'jsonrpc' => '2.0',
        'id' => 20,
        'method' => 'tools/list',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass]],
    ], JSON_THROW_ON_ERROR), ['Mcp-Method' => 'tools/list'], token: 'tok-cite');
    $listRes->assertOk();

    $byName = [];
    foreach ($listRes->json('result.tools') as $tool) {
        $byName[$tool['name']] = $tool;
    }

    expect($byName['office_search']['outputSchema']['$defs'] ?? [])->toHaveKeys(['searchMatch', 'searchDocumentMatch', 'searchSheetMatch'])
        ->and(json_encode($byName['office_search']['outputSchema'], JSON_THROW_ON_ERROR))->toContain('"matches"')
        ->and($byName['office_prepare']['inputSchema']['$defs'] ?? [])->toHaveKeys(['textCommentCitation', 'textAddCommentArguments'])
        ->and(json_encode($byName['office_describe']['outputSchema'], JSON_THROW_ON_ERROR))->toContain('text.add_comment@1');

    // Read block via MCP to obtain valid read_token, then prepare text.add_comment@1 with document_block citation.
    $readRes = mcpPost($this, json_encode([
        'jsonrpc' => '2.0',
        'id' => 21,
        'method' => 'tools/call',
        'params' => [
            'name' => 'office_read',
            'arguments' => ['resource_id' => $fix->office->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']],
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass],
        ],
    ], JSON_THROW_ON_ERROR), ['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'office_read'], token: 'tok-cite');
    $readRes->assertOk();
    $readToken = $readRes->json('result.structuredContent.result.read_token');
    expect($readToken)->toBeString();

    $prepRes = mcpPost($this, json_encode([
        'jsonrpc' => '2.0',
        'id' => 22,
        'method' => 'tools/call',
        'params' => [
            'name' => 'office_prepare',
            'arguments' => [
                'resource_id' => $fix->office->node->id,
                'command' => 'text.add_comment@1',
                'read_token' => $readToken,
                'arguments' => [
                    'block_id' => 'p42',
                    'body' => 'Check referenced block via MCP',
                    'citation' => [
                        'kind' => 'document_block',
                        'resource_id' => $fix->office->node->id,
                        'block_id' => 'p42',
                    ],
                ],
            ],
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass],
        ],
    ], JSON_THROW_ON_ERROR), ['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'office_prepare'], token: 'tok-cite');
    $prepRes->assertOk();
    expect($prepRes->json('result.isError'))->toBeFalse()
        ->and($prepRes->json('result.structuredContent.ok'))->toBeTrue()
        ->and($prepRes->json('result.structuredContent.result.proposal_id'))->toBeString();
});

test('ToolCatalog availableToolNames matches tools/list for read and draft roles', function (): void {
    $fix = new McpTestFixture($this->app);
    $catalog = $this->app->make(ToolCatalog::class);

    $readerNames = $catalog->availableToolNames($fix->office->context, ['office.read']);
    $authorNames = $catalog->availableToolNames($fix->office->context, ['office.read', 'office.draft']);

    expect($readerNames)->toBe([
        'office_describe',
        'office_read',
        'office_search',
    ])->and($authorNames)->toBe([
        'office_describe',
        'office_prepare',
        'office_read',
        'office_search',
        'office_status',
        'office_verify',
        'workspace_proposal_status',
    ]);
});

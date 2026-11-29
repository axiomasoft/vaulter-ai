<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Testing\TestResponse;
use Vaulter\Ai\Mcp\Http\McpHeaders;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

function mcpPost(
    OfficeTestCase $test,
    string $rawBody,
    array $headers = [],
    string $token = 'tok-a',
): TestResponse {
    $defaultHeaders = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json, text/event-stream',
        'Content-Type' => 'application/json',
        'MCP-Protocol-Version' => McpHeaders::PROTOCOL_VERSION,
        'Origin' => 'https://app.example.test',
    ];
    foreach ($headers as $k => $v) {
        if ($v === null) {
            unset($defaultHeaders[$k]);
        } else {
            $defaultHeaders[$k] = $v;
        }
    }

    $server = [];
    foreach ($defaultHeaders as $k => $v) {
        $key = 'HTTP_'.strtoupper(str_replace('-', '_', $k));
        if ($key === 'HTTP_CONTENT_TYPE') {
            $server['CONTENT_TYPE'] = $v;
        } else {
            $server[$key] = $v;
        }
    }

    return $test->call('POST', '/mcp/office', [], [], [], $server, $rawBody);
}

test('GET /mcp/office returns 405 with Allow: POST and disabled config returns 404', function (): void {
    new McpTestFixture($this->app, enableRoutes: true);

    $this->get('/mcp/office')->assertStatus(405)->assertHeader('Allow', 'POST');
});

test('disabled config registers no MCP routes and returns 404 on both endpoints', function (): void {
    new McpTestFixture($this->app, enableRoutes: false);

    $this->post('/mcp/office')->assertStatus(404);
    $this->get('/.well-known/oauth-protected-resource/mcp/office')->assertStatus(404);
});

test('server/discover, tools/list, and tools/call enforce headers, cache headers, base64 Mcp-Name, and RPC types', function (): void {
    $fix = new McpTestFixture($this->app);

    // 1. server/discover
    $discoverBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'server/discover',
        'params' => [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass,
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $res = mcpPost($this, $discoverBody, ['Mcp-Method' => 'server/discover']);
    $res->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Vary', 'Authorization, Origin');
    $json = $res->json();
    expect($json['id'])->toBe(1)
        ->and($json['result']['resultType'])->toBe('complete')
        ->and($json['result']['supportedVersions'])->toBe(['2026-07-28'])
        ->and($json['result']['cacheScope'])->toBe('private')
        ->and($json['result']['ttlMs'])->toBe(0)
        ->and($json['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'])->toBe('vaulter-office');

    // 2. tools/list
    $listBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 'list-1',
        'method' => 'tools/list',
        'params' => [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass,
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $listRes = mcpPost($this, $listBody, ['Mcp-Method' => 'tools/list']);
    $listRes->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($listRes->json('id'))->toBe('list-1')
        ->and(array_column($listRes->json('result.tools'), 'name'))->toBe([
            'office_describe',
            'office_prepare',
            'office_read',
            'office_search',
            'office_status',
            'office_verify',
            'workspace_proposal_status',
        ]);

    // 3. tools/call with RFC2047-like base64 Mcp-Name header
    $b64Name = '=?base64?'.base64_encode('office_search').'?=';
    $callBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => 'tools/call',
        'params' => [
            'name' => 'office_search',
            'arguments' => ['query' => 'Договор'],
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass,
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $callRes = mcpPost($this, $callBody, ['Mcp-Method' => 'tools/call', 'Mcp-Name' => $b64Name]);
    $callRes->assertOk();
    expect($callRes->json('result.resultType'))->toBe('complete')
        ->and($callRes->json('result.isError'))->toBeFalse()
        ->and($callRes->json('result.structuredContent.ok'))->toBeTrue();
});

test('transport rejects bad Origin, Content-Type, Accept, 1 MiB+1 body, invalid JSON, array, header mismatch, version, and unknown method', function (): void {
    new McpTestFixture($this->app);

    $validBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'server/discover',
        'params' => [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass,
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    // Bad Origin -> 403
    mcpPost($this, $validBody, ['Origin' => 'https://evil.example.test', 'Mcp-Method' => 'server/discover'])->assertStatus(403);

    // Bad Content-Type -> 415
    mcpPost($this, $validBody, ['Content-Type' => 'text/plain', 'Mcp-Method' => 'server/discover'])->assertStatus(415);

    // Missing SSE in Accept -> 406
    mcpPost($this, $validBody, ['Accept' => 'application/json', 'Mcp-Method' => 'server/discover'])->assertStatus(406);

    // 1 MiB passes to JSON parse, 1 MiB + 1 -> 413
    $oversize = str_repeat('a', 1_048_577);
    mcpPost($this, $oversize, ['Mcp-Method' => 'server/discover'])->assertStatus(413);

    // Malformed JSON -> 400 -32700 without id
    $badJson = mcpPost($this, '{bad', ['Mcp-Method' => 'server/discover']);
    $badJson->assertStatus(400);
    expect($badJson->json('error.code'))->toBe(-32700)
        ->and(array_key_exists('id', $badJson->json()))->toBeFalse();

    // JSON array -> 400 -32600
    $arrJson = mcpPost($this, '[]', ['Mcp-Method' => 'server/discover']);
    $arrJson->assertStatus(400);
    expect($arrJson->json('error.code'))->toBe(-32600);

    // Notification without id -> 202 empty body
    $notif = json_encode([
        'jsonrpc' => '2.0',
        'method' => 'notifications/initialized',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']],
    ], JSON_THROW_ON_ERROR);
    $notifRes = mcpPost($this, $notif);
    $notifRes->assertStatus(202);
    expect($notifRes->getContent())->toBe('');

    // Header mismatch -> 400 -32020
    $mismatch = mcpPost($this, $validBody, ['Mcp-Method' => 'tools/list']);
    $mismatch->assertStatus(400);
    expect($mismatch->json('error.code'))->toBe(-32020);

    // Unsupported version -> 400 -32022
    $badVerBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 9,
        'method' => 'server/discover',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2025-01-01', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass]],
    ], JSON_THROW_ON_ERROR);
    $badVer = mcpPost($this, $badVerBody, ['MCP-Protocol-Version' => '2025-01-01', 'Mcp-Method' => 'server/discover']);
    $badVer->assertStatus(400);
    expect($badVer->json('error.code'))->toBe(-32022)
        ->and($badVer->json('error.data.supported'))->toBe(['2026-07-28'])
        ->and($badVer->json('error.data.requested'))->toBe('2025-01-01');

    // Unknown method -> 404 -32601
    $unkBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 10,
        'method' => 'unknown/method',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass]],
    ], JSON_THROW_ON_ERROR);
    $unk = mcpPost($this, $unkBody, ['Mcp-Method' => 'unknown/method']);
    $unk->assertStatus(404);
    expect($unk->json('error.code'))->toBe(-32601);
});

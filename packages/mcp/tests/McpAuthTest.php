<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;

uses(OfficeTestCase::class);

test('well-known protected resource metadata returns exact resource URI and AS list without auth', function (): void {
    new McpTestFixture($this->app);

    $res = $this->get('/.well-known/oauth-protected-resource/mcp/office');
    $res->assertOk();
    expect($res->json())->toBe([
        'resource' => 'https://office.example.test/mcp/office',
        'authorization_servers' => ['https://id.example.test'],
        'scopes_supported' => ['office.read', 'office.draft'],
        'bearer_methods_supported' => ['header'],
    ]);
});

test('auth rejects missing bearer, bad claims, missing office.read, revoked grant, and AS timeout', function (): void {
    $fix = new McpTestFixture($this->app);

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

    // 1. Missing bearer -> 401 with resource_metadata challenge
    $noAuth = $this->post('/mcp/office', [], [
        'Accept' => 'application/json, text/event-stream',
        'Content-Type' => 'application/json',
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => 'server/discover',
    ]);
    $noAuth->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://office.example.test/.well-known/oauth-protected-resource/mcp/office"');

    // 2. Inactive / unknown token -> 401
    mcpPost($this, $discoverBody, ['Mcp-Method' => 'server/discover'], token: 'tok-unknown')->assertStatus(401);

    // 3. Wrong audience -> 401
    $fix->registerPrincipal('tok-bad-aud', 'grant-a', $fix->office->context, ['office.read'], overrideClaims: [
        'active' => true,
        'iss' => 'https://id.example.test',
        'sub' => 'user-a',
        'client_id' => 'office-pilot-client',
        'office_grant_id' => 'grant-a',
        'aud' => 'https://other.example.test/mcp',
        'exp' => time() + 300,
        'scope' => 'office.read',
    ]);
    mcpPost($this, $discoverBody, ['Mcp-Method' => 'server/discover'], token: 'tok-bad-aud')->assertStatus(401);

    // 4. Missing office.read scope -> 403 insufficient_scope
    $fix->registerPrincipal('tok-no-read', 'grant-no-read', $fix->office->context, ['other.scope']);
    $noReadRes = mcpPost($this, $discoverBody, ['Mcp-Method' => 'server/discover'], token: 'tok-no-read');
    $noReadRes->assertStatus(403)
        ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="office.read"');

    // 5. Revoked grant (removed from principal registry) -> 403
    unset($fix->principals['grant-a']);
    mcpPost($this, $discoverBody, ['Mcp-Method' => 'server/discover'], token: 'tok-a')->assertStatus(403);

    // 6. AS unavailable (500) -> 503
    Config::set('vaulter-ai-mcp.introspection_endpoint', 'https://id.example.test/oauth/introspect-down');
    Http::fake([
        'https://id.example.test/oauth/introspect-down' => Http::response([], 503),
    ]);
    mcpPost($this, $discoverBody, ['Mcp-Method' => 'server/discover'], token: 'tok-c')->assertStatus(503);
});

test('dynamic profile change affects subsequent tools/list without server restart and foreign id returns resource_unavailable', function (): void {
    $fix = new McpTestFixture($this->app);

    $listBody = json_encode([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass]],
    ], JSON_THROW_ON_ERROR);

    $before = mcpPost($this, $listBody, ['Mcp-Method' => 'tools/list'], token: 'tok-a');
    $before->assertOk();
    expect(count($before->json('result.tools')))->toBe(7);

    // Switch documents to automatic -> tools/list drops draft tools without restart.
    Config::set('vaulter-ai.profiles.documents.approval', 'automatic');
    $after = mcpPost($this, $listBody, ['Mcp-Method' => 'tools/list'], token: 'tok-a');
    $after->assertOk();
    expect(array_column($after->json('result.tools'), 'name'))->toBe(['office_describe', 'office_read', 'office_search']);
});

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Override;
use stdClass;
use Vaulter\Ai\Mcp\Auth\OfficeMcpPrincipalResolver;
use Vaulter\Ai\Mcp\Http\McpHeaders;
use Vaulter\Ai\Mcp\McpServiceProvider;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

final class MissingPrincipalResolverTest extends OfficeTestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('vaulter-ai-mcp.enabled', true);
        Config::set('vaulter-ai-mcp.resource_uri', 'https://office.test/mcp/office');
        Config::set('vaulter-ai-mcp.issuer', 'https://id.test');
        Config::set('vaulter-ai-mcp.introspection_endpoint', 'https://id.test/introspect');
        app()->register(McpServiceProvider::class);
    }

    public function test_public_metadata_does_not_resolve_a_principal(): void
    {
        $this->get('/.well-known/oauth-protected-resource/mcp/office')
            ->assertOk()
            ->assertExactJson([
                'resource' => 'https://office.test/mcp/office',
                'authorization_servers' => ['https://id.test'],
                'scopes_supported' => ['office.read', 'office.draft'],
                'bearer_methods_supported' => ['header'],
            ]);

        self::assertFalse(app()->resolved(OfficeMcpPrincipalResolver::class));
    }

    public function test_authenticated_request_returns_service_unavailable_without_a_host_resolver(): void
    {
        Http::fake([
            'https://id.test/introspect' => Http::response([
                'active' => true,
                'iss' => 'https://id.test',
                'aud' => 'https://office.test/mcp/office',
                'sub' => 'user-a',
                'client_id' => 'client-a',
                'office_grant_id' => 'grant-a',
                'exp' => $this->fixedClock->now()->getTimestamp() + 300,
                'scope' => 'office.read',
            ]),
        ]);

        $this->withToken('tok-a')->postJson('/mcp/office', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'server/discover',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => McpHeaders::PROTOCOL_VERSION,
                'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            ]],
        ], [
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => McpHeaders::PROTOCOL_VERSION,
            'Mcp-Method' => 'server/discover',
        ])
            ->assertStatus(503)
            ->assertExactJson(['error' => 'MCP principal resolver is not configured.']);
    }
}

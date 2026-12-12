<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Testing\TestResponse;
use stdClass;
use Vaulter\Ai\Mcp\Http\McpHeaders;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

if (! function_exists(__NAMESPACE__.'\mcpPost')) {
    /**
     * @param  array<string, string|null>  $headers
     */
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
}

if (! function_exists(__NAMESPACE__.'\mcpCallTool')) {
    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>|null  $extraMeta
     */
    function mcpCallTool(
        OfficeTestCase $test,
        string $name,
        array $arguments,
        string $token = 'tok-a',
        ?array $extraMeta = null,
    ): TestResponse {
        $meta = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
        ];
        if ($extraMeta !== null) {
            $meta = array_merge($meta, $extraMeta);
        }

        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 11,
            'method' => 'tools/call',
            'params' => [
                'name' => $name,
                'arguments' => $arguments === [] ? new stdClass : $arguments,
                '_meta' => $meta,
            ],
        ], JSON_THROW_ON_ERROR);

        return mcpPost($test, $body, ['Mcp-Method' => 'tools/call', 'Mcp-Name' => $name], token: $token);
    }
}

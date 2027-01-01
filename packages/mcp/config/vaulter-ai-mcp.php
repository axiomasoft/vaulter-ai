<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('VAULTER_AI_MCP_ENABLED', false),
    'middleware' => ['throttle:vaulter-ai-mcp'],
    // Independent limits per IP and per bearer token across all MCP routes.
    'throttle' => [
        'max_attempts' => 60,
        'decay_seconds' => 60,
    ],
    'resource_uri' => env('VAULTER_AI_MCP_RESOURCE_URI', 'https://office.example.test/mcp/office'),
    'issuer' => env('VAULTER_AI_MCP_ISSUER', 'https://id.example.test'),
    'introspection_endpoint' => env('VAULTER_AI_MCP_INTROSPECTION_ENDPOINT', 'https://id.example.test/oauth/introspect'),
    'introspection_client_id' => env('VAULTER_AI_MCP_INTROSPECTION_CLIENT_ID', ''),
    'introspection_client_secret' => env('VAULTER_AI_MCP_INTROSPECTION_CLIENT_SECRET', ''),
    'introspection_timeout_seconds' => 3.0,
    // Token revocation may take up to introspection_cache_seconds to take effect.
    // Set either TTL to zero to disable caching for that result.
    'introspection_cache_seconds' => 30,
    'introspection_negative_cache_seconds' => 30,
    'allowed_origins' => [],
    'server_name' => env('VAULTER_AI_MCP_SERVER_NAME', 'vaulter-office'),
    'server_version' => env('VAULTER_AI_MCP_SERVER_VERSION', '0.1.0'),
    'proposal_route_name' => 'vaulter-ai.workspace.proposals.show',
    'max_body_bytes' => 1_048_576,
];

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Http;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JsonException;
use stdClass;
use Throwable;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Mcp\Auth\IntrospectOfficeToken;
use Vaulter\Ai\Mcp\Auth\McpAuthException;
use Vaulter\Ai\Mcp\Auth\McpPrincipal;
use Vaulter\Ai\Mcp\Auth\OfficeMcpPrincipalResolver;
use Vaulter\Ai\Mcp\CallTool;
use Vaulter\Ai\Mcp\ToolCatalog;

/**
 * MCP 2026-07-28 Streamable HTTP controller for POST /mcp/office and OAuth protected-resource metadata (P5.1, P5.2).
 */
final readonly class McpController
{
    public function __construct(
        private ConfigRepository $config,
        private IntrospectOfficeToken $introspector,
        private OfficeMcpPrincipalResolver $principalResolver,
        private ToolCatalog $catalog,
        private CallTool $callTool,
    ) {}

    public function metadata(): JsonResponse
    {
        $resourceUri = (string) $this->config->get('vaulter-ai-mcp.resource_uri', '');
        $issuer = (string) $this->config->get('vaulter-ai-mcp.issuer', '');

        return new JsonResponse([
            'resource' => $resourceUri,
            'authorization_servers' => [$issuer],
            'scopes_supported' => ['office.read', 'office.draft'],
            'bearer_methods_supported' => ['header'],
        ], 200);
    }

    public function methodNotAllowed(): Response
    {
        return new Response('', 405, ['Allow' => 'POST']);
    }

    public function handle(Request $request): JsonResponse|Response
    {
        $resourceUri = (string) $this->config->get('vaulter-ai-mcp.resource_uri', '');
        $allowedOrigins = $this->config->get('vaulter-ai-mcp.allowed_origins', []);
        if (! is_array($allowedOrigins)) {
            $allowedOrigins = [];
        }

        // 1. Origin check (before Office / auth).
        if (! McpHeaders::isOriginAllowed($request, $allowedOrigins)) {
            return new JsonResponse(['error' => 'origin_not_allowed'], 403);
        }

        // 2. Bearer token extraction & RFC 7662 introspection + principal resolution.
        $challenge = $this->introspector->bearerChallenge($resourceUri);
        $bearer = $this->extractBearerToken($request);
        if ($bearer === null) {
            return new JsonResponse(['error' => 'authentication_required'], 401, ['WWW-Authenticate' => $challenge]);
        }

        try {
            $claims = $this->introspector->introspect($bearer);
            $principal = $this->principalResolver->resolve($claims);
        } catch (McpAuthException $e) {
            $headers = $e->wwwAuthenticate !== null ? ['WWW-Authenticate' => $e->wwwAuthenticate] : [];

            return new JsonResponse(['error' => $e->getMessage()], $e->status, $headers);
        }

        if (! $principal->hasScope('office.read')) {
            return new JsonResponse(
                ['error' => 'insufficient_scope'],
                403,
                ['WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="office.read"'],
            );
        }

        // 3. Content negotiation & bounded body size (1 MiB).
        if (! McpHeaders::isJsonContentType($request)) {
            return new JsonResponse(['error' => 'unsupported_media_type'], 415);
        }
        if (! McpHeaders::acceptsJsonAndSse($request)) {
            return new JsonResponse(['error' => 'not_acceptable'], 406);
        }

        $maxBytes = (int) $this->config->get('vaulter-ai-mcp.max_body_bytes', 1_048_576);
        $rawBody = McpHeaders::readBoundedBody($request, $maxBytes);
        if ($rawBody === null) {
            return new JsonResponse(['error' => 'payload_too_large'], 413);
        }

        // 4. Parse JSON as stdClass / list.
        try {
            $rpc = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->rpcError(null, -32700, 'Parse error', 400);
        }

        if (! $rpc instanceof stdClass || ($rpc->jsonrpc ?? null) !== '2.0' || ! is_string($rpc->method ?? null)) {
            return $this->rpcError(null, -32600, 'Invalid Request', 400);
        }

        $isNotification = ! property_exists($rpc, 'id');
        $rpcId = $isNotification ? null : $rpc->id;
        if (! $isNotification && ! is_string($rpcId) && ! is_int($rpcId)) {
            return $this->rpcError(null, -32600, 'Invalid Request', 400);
        }

        $method = $rpc->method;
        $params = property_exists($rpc, 'params') ? $rpc->params : null;

        // 5. Required body _meta validation.
        if (! $params instanceof stdClass || ! property_exists($params, '_meta') || ! $params->_meta instanceof stdClass) {
            return $this->rpcError($rpcId, -32602, 'Invalid params: missing _meta', 400);
        }

        $meta = $params->_meta;
        $bodyVersion = $meta->{'io.modelcontextprotocol/protocolVersion'} ?? null;
        if (! is_string($bodyVersion) || $bodyVersion === '') {
            return $this->rpcError($rpcId, -32602, 'Invalid params: missing protocolVersion', 400);
        }

        if ($isNotification) {
            // Notifications use NotificationMetaObject; accepted & ignored -> 202 empty body.
            return new Response('', 202);
        }

        $clientCaps = $meta->{'io.modelcontextprotocol/clientCapabilities'} ?? null;
        if (! $clientCaps instanceof stdClass) {
            return $this->rpcError($rpcId, -32602, 'Invalid params: missing clientCapabilities', 400);
        }

        // 6. Mirror HTTP headers (MCP-Protocol-Version, Mcp-Method, Mcp-Name for tools/call).
        $headerVersion = McpHeaders::decodeHeaderValue($request->headers->get('MCP-Protocol-Version'));
        $headerMethod = McpHeaders::decodeHeaderValue($request->headers->get('Mcp-Method'));
        if ($headerVersion === null || $headerMethod === null
            || $headerVersion !== $bodyVersion
            || $headerMethod !== $method) {
            return $this->rpcError($rpcId, -32020, 'Protocol header mismatch', 400);
        }

        $toolName = null;
        if ($method === 'tools/call') {
            $toolName = $params->name ?? null;
            $headerName = McpHeaders::decodeHeaderValue($request->headers->get('Mcp-Name'));
            if (! is_string($toolName) || $toolName === '' || $headerName === null || $headerName !== $toolName) {
                return $this->rpcError($rpcId, -32020, 'Mcp-Name header mismatch', 400);
            }
        }

        // 7. Protocol version support check.
        if ($bodyVersion !== McpHeaders::PROTOCOL_VERSION) {
            return $this->rpcError($rpcId, -32022, 'Unsupported protocol version', 400, (object) [
                'supported' => [McpHeaders::PROTOCOL_VERSION],
                'requested' => $bodyVersion,
            ]);
        }

        // 8. Dispatch method.
        return match ($method) {
            'server/discover' => $this->handleDiscover($rpcId),
            'tools/list' => $this->handleToolsList($rpcId, $principal),
            'tools/call' => $this->handleToolsCall($rpcId, $principal, (string) $toolName, $params->arguments ?? new stdClass, $meta),
            default => $this->rpcError($rpcId, -32601, 'Method not found', 404),
        };
    }

    private function handleDiscover(string|int $rpcId): JsonResponse
    {
        $serverName = (string) $this->config->get('vaulter-ai-mcp.server_name', 'vaulter-office');
        $serverVersion = (string) $this->config->get('vaulter-ai-mcp.server_version', '0.1.0');

        $result = (object) [
            'resultType' => 'complete',
            'supportedVersions' => [McpHeaders::PROTOCOL_VERSION],
            'capabilities' => (object) [
                'tools' => new stdClass,
            ],
            '_meta' => (object) [
                'io.modelcontextprotocol/serverInfo' => (object) [
                    'name' => $serverName,
                    'version' => $serverVersion,
                ],
            ],
            'cacheScope' => 'private',
            'ttlMs' => 0,
        ];

        return $this->rpcSuccess($rpcId, $result, [
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Authorization, Origin',
        ]);
    }

    private function handleToolsList(string|int $rpcId, McpPrincipal $principal): JsonResponse
    {
        $tools = $this->catalog->forPrincipal($principal);

        $result = (object) [
            'resultType' => 'complete',
            'tools' => $tools,
            'cacheScope' => 'private',
            'ttlMs' => 0,
        ];

        return $this->rpcSuccess($rpcId, $result, [
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Authorization, Origin',
        ]);
    }

    private function handleToolsCall(string|int $rpcId, McpPrincipal $principal, string $toolName, mixed $arguments, stdClass $meta): JsonResponse
    {
        try {
            $result = $this->callTool->handle($principal, $toolName, $arguments, $meta);

            return $this->rpcSuccess($rpcId, $result);
        } catch (OfficeException $e) {
            return $this->rpcError($rpcId, -32602, $e->getMessage() !== '' ? $e->getMessage() : 'Invalid tool', 400);
        } catch (Throwable) {
            return $this->rpcError($rpcId, -32603, 'Internal error', 500);
        }
    }

    private function extractBearerToken(Request $request): ?string
    {
        $auth = $request->headers->get('Authorization');
        if (! is_string($auth) || ! preg_match('/\ABearer\s+(\S+)\z/i', trim($auth), $m)) {
            return null;
        }

        return $m[1];
    }

    private function rpcSuccess(string|int $rpcId, stdClass $result, array $headers = []): JsonResponse
    {
        $payload = (object) [
            'jsonrpc' => '2.0',
            'id' => $rpcId,
            'result' => $result,
        ];

        return new JsonResponse($payload, 200, $headers);
    }

    private function rpcError(string|int|null $rpcId, int $code, string $message, int $httpStatus, ?stdClass $data = null): JsonResponse
    {
        $error = (object) [
            'code' => $code,
            'message' => $message,
        ];
        if ($data !== null) {
            $error->data = $data;
        }

        $payload = new stdClass;
        $payload->jsonrpc = '2.0';
        if ($rpcId !== null) {
            $payload->id = $rpcId;
        }
        $payload->error = $error;

        return new JsonResponse($payload, $httpStatus);
    }
}

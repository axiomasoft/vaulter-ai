<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Auth;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Vaulter\Ai\Core\Contracts\Clock;

/**
 * RFC 7662 OAuth 2.0 token introspection client for MCP requests (P5.2).
 */
final readonly class IntrospectOfficeToken
{
    public function __construct(
        private HttpFactory $http,
        private ConfigRepository $config,
        private Clock $clock,
        private ?CacheRepository $cache = null,
    ) {}

    /**
     * @return array{issuer: string, sub: string, client_id: string, office_grant_id: string, scopes: list<string>}
     */
    public function introspect(string $token): array
    {
        $rawEndpoint = $this->config->get('vaulter-ai-mcp.introspection_endpoint', '');
        $endpoint = is_string($rawEndpoint) ? $rawEndpoint : '';
        $rawResourceUri = $this->config->get('vaulter-ai-mcp.resource_uri', '');
        $resourceUri = is_string($rawResourceUri) ? $rawResourceUri : '';
        $rawExpectedIssuer = $this->config->get('vaulter-ai-mcp.issuer', '');
        $expectedIssuer = is_string($rawExpectedIssuer) ? $rawExpectedIssuer : '';
        $rawClientId = $this->config->get('vaulter-ai-mcp.introspection_client_id', '');
        $clientId = is_string($rawClientId) ? $rawClientId : '';
        if ($endpoint === '' || $resourceUri === '' || $expectedIssuer === '') {
            throw new McpAuthException(503, 'MCP OAuth introspection is not configured.');
        }

        $challenge = $this->bearerChallenge($resourceUri);

        $positiveTtl = $this->cacheSeconds('introspection_cache_seconds');
        $negativeTtl = $this->cacheSeconds('introspection_negative_cache_seconds');
        $context = hash('sha256', implode("\0", [$endpoint, $resourceUri, $expectedIssuer, $clientId]));
        $key = 'vaulter-ai-mcp:introspection:'.$context.':'.hash('sha256', $token);
        $cached = $this->cache?->get($key);
        if ($negativeTtl > 0 && is_string($cached)) {
            throw new McpAuthException(401, $cached, $challenge);
        }

        $hit = $positiveTtl > 0 && is_array($cached);
        $claims = $hit ? $cached : $this->fetchClaims($endpoint, $token, $challenge, $clientId);
        $now = $this->clock->now()->getTimestamp();
        try {
            $result = $this->validateClaims($claims, $expectedIssuer, $resourceUri, $challenge, $now);
        } catch (McpAuthException $e) {
            // Skip caching time-dependent not-yet-valid failures so tokens work immediately once nbf passes.
            if ($e->status === 401 && $negativeTtl > 0 && $e->getMessage() !== 'Token not yet valid.') {
                $this->cache?->put($key, $e->getMessage(), $negativeTtl);
            }

            throw $e;
        }

        if (! $hit && $positiveTtl > 0 && is_array($claims) && is_int($claims['exp'] ?? null)) {
            // Keep only the fields needed to repeat validation, never the full response.
            $fields = ['active', 'iss', 'sub', 'client_id', 'office_grant_id', 'aud', 'exp', 'nbf', 'scope'];
            $this->cache?->put($key, array_intersect_key($claims, array_flip($fields)), min($positiveTtl, $claims['exp'] - $now));
        }

        return $result;
    }

    private function cacheSeconds(string $setting): int
    {
        $seconds = $this->config->get('vaulter-ai-mcp.'.$setting, 30);

        return is_numeric($seconds) ? max(0, (int) $seconds) : 30;
    }

    private function fetchClaims(string $endpoint, string $token, string $challenge, string $clientId): mixed
    {
        $rawTimeout = $this->config->get('vaulter-ai-mcp.introspection_timeout_seconds', 3.0);
        $timeout = is_int($rawTimeout) || is_float($rawTimeout) ? (float) $rawTimeout : (is_numeric($rawTimeout) ? (float) $rawTimeout : 3.0);
        $rawClientSecret = $this->config->get('vaulter-ai-mcp.introspection_client_secret', '');
        $clientSecret = is_string($rawClientSecret) ? $rawClientSecret : '';

        try {
            $pending = $this->http
                ->createPendingRequest()
                ->timeout($timeout > 0 ? $timeout : 3.0)
                ->withoutRedirecting()
                ->asForm();
            if ($clientId !== '' || $clientSecret !== '') {
                $pending = $pending->withBasicAuth($clientId, $clientSecret);
            }
            $response = $pending->post($endpoint, [
                'token' => $token,
                'token_type_hint' => 'access_token',
            ]);
        } catch (ConnectionException) {
            throw new McpAuthException(503, 'Authorization server unavailable.');
        }

        if ($response->serverError()) {
            throw new McpAuthException(503, 'Authorization server unavailable.');
        }
        if (! $response->successful()) {
            throw new McpAuthException(401, 'Token introspection rejected.', $challenge);
        }

        return $response->json();
    }

    /**
     * @return array{issuer: string, sub: string, client_id: string, office_grant_id: string, scopes: list<string>}
     */
    private function validateClaims(mixed $claims, string $expectedIssuer, string $resourceUri, string $challenge, int $now): array
    {
        if (! is_array($claims) || ($claims['active'] ?? false) !== true) {
            throw new McpAuthException(401, 'Token is inactive.', $challenge);
        }

        $sub = $claims['sub'] ?? null;
        $cid = $claims['client_id'] ?? null;
        $grantId = $claims['office_grant_id'] ?? null;
        $iss = $claims['iss'] ?? null;
        if (! is_string($sub) || $sub === ''
            || ! is_string($cid) || $cid === ''
            || ! is_string($grantId) || $grantId === ''
            || ! is_string($iss) || ! hash_equals($expectedIssuer, $iss)) {
            throw new McpAuthException(401, 'Invalid token claims.', $challenge);
        }

        $exp = $claims['exp'] ?? null;
        if (! is_int($exp) || $exp <= $now) {
            throw new McpAuthException(401, 'Token expired.', $challenge);
        }
        $nbf = $claims['nbf'] ?? null;
        if ($nbf !== null && (! is_int($nbf) || $nbf > $now)) {
            throw new McpAuthException(401, 'Token not yet valid.', $challenge);
        }

        $aud = $claims['aud'] ?? null;
        $audMatch = is_string($aud)
            ? hash_equals($resourceUri, $aud)
            : (is_array($aud) && in_array($resourceUri, array_filter($aud, is_string(...)), true));
        if (! $audMatch) {
            throw new McpAuthException(401, 'Token audience mismatch.', $challenge);
        }

        $rawScope = $claims['scope'] ?? '';
        $parts = is_string($rawScope) && trim($rawScope) !== '' ? preg_split('/\s+/', trim($rawScope)) : [];
        $scopes = is_array($parts)
            ? array_values(array_unique(array_filter($parts, static fn (string $s): bool => $s !== '')))
            : [];

        return [
            'issuer' => $iss,
            'sub' => $sub,
            'client_id' => $cid,
            'office_grant_id' => $grantId,
            'scopes' => $scopes,
        ];
    }

    public function bearerChallenge(string $resourceUri): string
    {
        $metadataUrl = self::protectedResourceMetadataUrl($resourceUri);

        return 'Bearer resource_metadata="'.$metadataUrl.'"';
    }

    public static function protectedResourceMetadataUrl(string $resourceUri): string
    {
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):\/\/(\[[^\]]+\]|[^:\/?#]+)(?::(\d+))?(\/[^?#]*)?/', $resourceUri, $matches) !== 1) {
            return '/.well-known/oauth-protected-resource/mcp/office';
        }
        $port = ($matches[3] ?? '') !== '' ? ':'.$matches[3] : '';
        $path = ($matches[4] ?? '') !== '' ? $matches[4] : '/mcp/office';

        return $matches[1].'://'.$matches[2].$port.'/.well-known/oauth-protected-resource'.$path;
    }
}

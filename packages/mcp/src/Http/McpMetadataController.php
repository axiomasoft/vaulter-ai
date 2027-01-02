<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Http;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;

final readonly class McpMetadataController
{
    public function __construct(private ConfigRepository $config) {}

    public function __invoke(): JsonResponse
    {
        $resourceUri = $this->configString('vaulter-ai-mcp.resource_uri');
        $issuer = $this->configString('vaulter-ai-mcp.issuer');

        return new JsonResponse([
            'resource' => $resourceUri,
            'authorization_servers' => [$issuer],
            'scopes_supported' => ['office.read', 'office.draft'],
            'bearer_methods_supported' => ['header'],
        ], 200);
    }

    private function configString(string $key): string
    {
        $value = $this->config->get($key, '');

        return is_scalar($value) ? (string) $value : '';
    }
}

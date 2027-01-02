<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Auth;

use Override;

final class UnconfiguredOfficeMcpPrincipalResolver implements OfficeMcpPrincipalResolver
{
    #[Override]
    public function resolve(array $claims): never
    {
        throw new McpAuthException(503, 'MCP principal resolver is not configured.');
    }
}

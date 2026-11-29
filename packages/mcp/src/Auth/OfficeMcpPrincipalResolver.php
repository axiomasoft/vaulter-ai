<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Auth;

/**
 * Host contract resolving verified OAuth introspection claims into an Office CallContext & scopes (P5.2).
 */
interface OfficeMcpPrincipalResolver
{
    /**
     * @param  array{issuer: string, sub: string, client_id: string, office_grant_id: string, scopes: list<string>}  $claims
     *
     * @throws McpAuthException
     */
    public function resolve(array $claims): McpPrincipal;
}

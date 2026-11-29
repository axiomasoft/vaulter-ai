<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Auth;

use Vaulter\Ai\Core\Data\CallContext;

final readonly class McpPrincipal
{
    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public CallContext $context,
        public array $scopes,
        public string $issuer,
        public string $subject,
        public string $clientId,
        public string $grantId,
    ) {}

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}

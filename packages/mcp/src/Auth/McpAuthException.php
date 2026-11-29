<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Auth;

use RuntimeException;

final class McpAuthException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly ?string $wwwAuthenticate = null,
    ) {
        parent::__construct($message);
    }
}

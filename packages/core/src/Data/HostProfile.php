<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Data;

use Vaulter\Ai\Core\Enums\ApprovalMode;

/**
 * Host profile configuration governing allowed commands, executor, and approval mode.
 */
final readonly class HostProfile
{
    /**
     * @param  list<string>  $commands
     * @param  list<string>  $additionalReadSelectors
     * @param  list<string>  $allowedConnections
     * @param  array<string, string>  $connectionRecipients
     */
    public function __construct(
        public string $name,
        public string $executor,
        public ?string $providerConnection,
        public array $commands,
        public ApprovalMode $approval,
        public string $revision = '1',
        public ?int $maxTokens = null,
        public ?int $maxCostMicros = null,
        public int $inputCostMicrosPerMillion = 0,
        public int $outputCostMicrosPerMillion = 0,
        public bool $requireHostRevision = false,
        public array $additionalReadSelectors = [],
        public string $modelToolSchema = 'native',
        public bool $consentRequired = false,
        public array $allowedConnections = [],
        public array $connectionRecipients = [],
        public ?int $maxOutputTokens = null,
    ) {}

    public function requestMaxOutputTokens(int $portDefault): int
    {
        $cap = $this->maxOutputTokens ?? $portDefault;
        if ($this->maxTokens === null) {
            return max(1, $cap);
        }

        return max(1, min($cap, $this->maxTokens));
    }

    public function withProviderConnection(string $connection): self
    {
        return clone($this, ['providerConnection' => $connection]);
    }

    public function recipientForConnection(string $connection): string
    {
        return $this->connectionRecipients[$connection] ?? $connection;
    }

    public function acceptsHostRevision(?string $savedRevision, CallContext $context): bool
    {
        return ! $this->requireHostRevision
            || ($savedRevision !== null && $savedRevision !== '' && hash_equals($savedRevision, $context->policyRevision));
    }

    public function exceedsUsageBudget(int $input, int $output): bool
    {
        return ($this->maxTokens !== null && $input + $output > $this->maxTokens)
            || ($this->maxCostMicros !== null &&
                ($input * $this->inputCostMicrosPerMillion + $output * $this->outputCostMicrosPerMillion) / 1000000 > $this->maxCostMicros);
    }
}

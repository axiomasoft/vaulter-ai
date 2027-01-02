<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Writing;

use Closure;
use stdClass;
use Vaulter\Ai\Core\Contracts\ConditionalGuardedCommandOwner;
use Vaulter\Ai\Core\Contracts\GuardedHostCommandExecutor;
use Vaulter\Ai\Core\Contracts\HostCommandExecutor;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Exceptions\OfficeException;

readonly class HostExecutorCommandOwner implements ConditionalGuardedCommandOwner
{
    /**
     * @param  list<string>  $commands
     * @param  class-string<HostCommandExecutor>  $executorType
     */
    public function __construct(
        private string $ownerKey,
        private array $commands,
        private ?HostCommandExecutor $executor = null,
        private string $executorType = HostCommandExecutor::class,
    ) {}

    public function key(): string
    {
        return $this->ownerKey;
    }

    public function supports(string $command, ?string $writeMode = null): bool
    {
        return $this->executor !== null && in_array($command, $this->commands, true);
    }

    public function supportsGuardedCommit(): bool
    {
        return $this->executor instanceof GuardedHostCommandExecutor;
    }

    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
    {
        $this->assertPreconditions($scope, $plan);

        return $this->requireExecutor()->commit($scope, $plan);
    }

    /** @param Closure(): void $assertCanCommit */
    public function commitGuarded(CommandScope $scope, PreparedPlan $plan, Closure $assertCanCommit): CommandOutcome
    {
        $executor = $this->requireExecutor();
        if (! $executor instanceof GuardedHostCommandExecutor) {
            throw OfficeException::unsupportedContent('The configured host executor does not support guarded commits.');
        }

        return $executor->commitGuarded($scope, $plan, function () use ($assertCanCommit, $scope, $plan): void {
            $assertCanCommit();
            $this->assertPreconditions($scope, $plan);
        });
    }

    /** Adapter-specific checks for a new write, inside the host transaction when guarded. */
    protected function assertPreconditions(CommandScope $scope, PreparedPlan $plan): void {}

    public function status(CommandScope $scope): CommandOutcome
    {
        return ($this->executor ?? throw OfficeException::operationUnknown())->status($scope);
    }

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
    {
        return $this->requireExecutor()->verify($context, $resourceId, $receiptId, $mode);
    }

    private function requireExecutor(): HostCommandExecutor
    {
        return $this->executor ?? throw OfficeException::unsupportedContent('No '.class_basename($this->executorType).' is configured.');
    }
}

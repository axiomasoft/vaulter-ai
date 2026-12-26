<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Writing;

use stdClass;
use Vaulter\Ai\Board\Commands\AddBoardNode;
use Vaulter\Ai\Board\Commands\ConnectBoardNodes;
use Vaulter\Ai\Board\Commands\UpdateBoardNode;
use Vaulter\Ai\Board\Contracts\BoardCommandExecutor;
use Vaulter\Ai\Core\Contracts\CommandOwner;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/**
 * CommandOwner bridging human-approved Board proposals to the host BoardCommandExecutor SPI.
 */
final readonly class BoardCommandOwner implements CommandOwner
{
    public const string KEY = 'vaulter.board@1';

    /** @var list<string> */
    private const array COMMANDS = [
        AddBoardNode::COMMAND,
        UpdateBoardNode::COMMAND,
        ConnectBoardNodes::COMMAND,
    ];

    public function __construct(
        private ?BoardCommandExecutor $executor = null,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function supports(string $command, ?string $writeMode = null): bool
    {
        return $this->executor !== null && in_array($command, self::COMMANDS, true);
    }

    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
    {
        if ($this->executor === null) {
            throw OfficeException::unsupportedContent('No BoardCommandExecutor is configured.');
        }

        return $this->executor->commit($scope, $plan);
    }

    public function status(CommandScope $scope): CommandOutcome
    {
        if ($this->executor === null) {
            throw OfficeException::operationUnknown();
        }

        return $this->executor->status($scope);
    }

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
    {
        if ($this->executor === null) {
            throw OfficeException::unsupportedContent('No BoardCommandExecutor is configured.');
        }

        return $this->executor->verify($context, $resourceId, $receiptId, $mode);
    }
}

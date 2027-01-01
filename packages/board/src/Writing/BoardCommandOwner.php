<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Writing;

use Vaulter\Ai\Board\Commands\AddBoardNode;
use Vaulter\Ai\Board\Commands\ConnectBoardNodes;
use Vaulter\Ai\Board\Commands\UpdateBoardNode;
use Vaulter\Ai\Board\Contracts\BoardCommandExecutor;
use Vaulter\Ai\Core\Writing\HostExecutorCommandOwner;

/**
 * CommandOwner bridging human-approved Board proposals to the host BoardCommandExecutor SPI.
 */
final readonly class BoardCommandOwner extends HostExecutorCommandOwner
{
    public const string KEY = 'vaulter.board@1';

    /** @var list<string> */
    private const array COMMANDS = [
        AddBoardNode::COMMAND,
        UpdateBoardNode::COMMAND,
        ConnectBoardNodes::COMMAND,
    ];

    public function __construct(
        ?BoardCommandExecutor $executor = null,
    ) {
        parent::__construct(self::KEY, self::COMMANDS, $executor, BoardCommandExecutor::class);
    }
}

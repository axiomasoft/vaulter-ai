<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Writing;

use Vaulter\Ai\Cloud\Commands\CreateCloudFolder;
use Vaulter\Ai\Cloud\Commands\RenameCloudNode;
use Vaulter\Ai\Cloud\Contracts\CloudCommandExecutor;
use Vaulter\Ai\Core\Writing\HostExecutorCommandOwner;

/**
 * CommandOwner bridging human-approved Cloud mutations to the host CloudCommandExecutor SPI.
 */
final readonly class CloudCommandOwner extends HostExecutorCommandOwner
{
    public const string KEY = 'vaulter.cloud@1';

    /** @var list<string> */
    private const array COMMANDS = [
        CreateCloudFolder::COMMAND,
        RenameCloudNode::COMMAND,
    ];

    public function __construct(
        ?CloudCommandExecutor $executor = null,
    ) {
        parent::__construct(self::KEY, self::COMMANDS, $executor, CloudCommandExecutor::class);
    }
}

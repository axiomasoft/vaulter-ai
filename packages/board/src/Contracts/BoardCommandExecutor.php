<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Contracts;

use Vaulter\Ai\Core\Contracts\GuardedHostCommandExecutor;
use Vaulter\Ai\Core\Contracts\HostCommandExecutor;

/**
 * Optional host SPI executing human-approved Board mutations, status queries, and verification.
 * Within a command scope, the same command_id returns the first outcome.
 * Hosts sharing Vaulter's connection can also implement GuardedHostCommandExecutor.
 *
 * @see GuardedHostCommandExecutor
 */
interface BoardCommandExecutor extends HostCommandExecutor {}

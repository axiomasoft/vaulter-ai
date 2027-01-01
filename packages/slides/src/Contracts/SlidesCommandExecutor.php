<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Contracts;

use Vaulter\Ai\Core\Contracts\GuardedHostCommandExecutor;
use Vaulter\Ai\Core\Contracts\HostCommandExecutor;

/**
 * Optional host SPI executing human-approved Slides mutations, status queries, and receipt verification.
 * Within a command scope, the same command_id returns the first outcome.
 * Hosts sharing Vaulter's connection can also implement GuardedHostCommandExecutor.
 *
 * @see GuardedHostCommandExecutor
 */
interface SlidesCommandExecutor extends HostCommandExecutor {}

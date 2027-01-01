<?php

declare(strict_types=1);

namespace Vaulter\Ai\LaravelAi;

use RuntimeException;

/** Interrupt the SDK generation loop without retrying a stopped or superseded run. */
final class AgentRunStopped extends RuntimeException {}

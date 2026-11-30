<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace\Wakeup;

use Closure;
use Vaulter\Ai\Core\Contracts\WakeupTransport;
use Vaulter\Ai\Core\Http\IdlePollBackoff;

/**
 * Wakeup transport relying on cursor-based database polling without PG LISTEN/NOTIFY.
 */
final class CursorPollWakeupTransport implements WakeupTransport
{
    public function publish(string $sessionId): void
    {
        // Cursor subscribers observe persisted chat events directly via bounded poll intervals.
    }

    /** @return Closure(int): bool */
    public function subscribe(string $sessionId): Closure
    {
        $backoff = new IdlePollBackoff;

        return static function (int $timeout) use ($backoff): bool {
            usleep(min(max($timeout, 1) * 1000, $backoff->after(0)));

            return true;
        };
    }
}

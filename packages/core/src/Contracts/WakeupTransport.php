<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Closure;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Out-of-band wakeup transport signaling new chat/run events without pinning DB sessions.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WakeupTransport
{
    public function publish(string $sessionId): void;

    /** @return Closure(int): bool Wait up to the given number of milliseconds for a wakeup. */
    public function subscribe(string $sessionId): Closure;
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace\Wakeup;

use Closure;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;
use Vaulter\Ai\Core\Contracts\WakeupTransport;
use Vaulter\Ai\Core\Http\IdlePollBackoff;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;

/**
 * Wakeup transport publishing notifications through Laravel Broadcasting/Events without PG LISTEN/NOTIFY.
 */
final class BroadcastWakeupTransport implements WakeupTransport
{
    /** @var array<string, bool> */
    private array $pending = [];

    public function __construct(
        private readonly OfficeDatabase $db,
        private readonly Container $container,
    ) {}

    public function publish(string $sessionId): void
    {
        $channel = WakeupChannel::forSession($this->db, $sessionId);
        $this->pending[$channel] = true;

        $this->db->afterCommit(function () use ($channel, $sessionId): void {
            if ($this->container->bound(Dispatcher::class)) {
                $this->container->make(Dispatcher::class)->dispatch('vaulter.ai.chat.wakeup', [[
                    'session_id' => $sessionId,
                    'channel' => $channel,
                ]]);
            }

            if (interface_exists(BroadcastFactory::class) && $this->container->bound(BroadcastFactory::class)) {
                try {
                    $broadcaster = $this->container->make(BroadcastFactory::class)->connection();
                    if ($broadcaster instanceof Broadcaster) {
                        $broadcaster->broadcast([$channel], 'vaulter.ai.chat.wakeup', [
                            'session_id' => $sessionId,
                            'channel' => $channel,
                        ]);
                    }
                } catch (Throwable) {
                    // Cursors remain authoritative if broadcast delivery fails transiently.
                }
            }
        });
    }

    /** @return Closure(int): bool */
    public function subscribe(string $sessionId): Closure
    {
        $channel = WakeupChannel::forSession($this->db, $sessionId);
        $backoff = new IdlePollBackoff;

        return function (int $timeout) use ($channel, $backoff): bool {
            if ($this->pending[$channel] ?? false) {
                unset($this->pending[$channel]);

                return true;
            }

            usleep(min(max($timeout, 1) * 1000, $backoff->after(0)));

            return true;
        };
    }
}

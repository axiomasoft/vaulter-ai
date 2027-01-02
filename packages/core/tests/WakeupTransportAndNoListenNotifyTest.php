<?php

declare(strict_types=1);

use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Contracts\Redis\Connection as RedisConnection;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Ai\Core\Contracts\WakeupTransport;
use Vaulter\Ai\Core\Workspace\ChatEventWakeup;
use Vaulter\Ai\Core\Workspace\Wakeup\BroadcastWakeupTransport;
use Vaulter\Ai\Core\Workspace\Wakeup\CursorPollWakeupTransport;
use Vaulter\Ai\Core\Workspace\Wakeup\PostgresNotifyWakeupTransport;
use Vaulter\Ai\Core\Workspace\Wakeup\RedisStreamsWakeupTransport;
use Vaulter\Ai\Tests\Support\LaravelAiTestCase;

uses(LaravelAiTestCase::class);

test('WakeupTransport exposes #[Spi(Implement)] and bypasses pg_notify/LISTEN for RedisStreams, Broadcast, and CursorPoll', function (): void {
    $attrs = (new ReflectionClass(WakeupTransport::class))->getAttributes(Spi::class);
    expect($attrs)->toHaveCount(1)
        ->and($attrs[0]->newInstance()->kind)->toBe(SpiKind::Implement)
        ->and($attrs[0]->newInstance()->since)->toBe('1.0');

    // 1. Default unset transport falls back cleanly to PostgresNotifyWakeupTransport (BC).
    app()->forgetScopedInstances();
    config()->set('vaulter-ai.chat.wakeup_transport', null);
    expect(app(WakeupTransport::class))->toBeInstanceOf(PostgresNotifyWakeupTransport::class);

    // 2. RedisStreamsWakeupTransport uses XADD + EXPIRE + XREVRANGE/XREAD and zero PG LISTEN/NOTIFY.
    $redisCalls = [];
    $fakeRedisConn = new class($redisCalls) implements RedisConnection
    {
        /** @param list<array{method: string, params: list<mixed>}> $calls */
        public function __construct(private array &$calls) {}

        public function subscribe($channels, Closure $callback): void {}

        public function psubscribe($channels, Closure $callback): void {}

        public function command($method, array $parameters = []): mixed
        {
            $this->calls[] = ['method' => (string) $method, 'params' => array_values($parameters)];

            return match (strtoupper((string) $method)) {
                'XADD' => '1700000000000-0',
                'XREVRANGE' => ['1700000000000-0' => ['wake' => '1']],
                'XREAD' => is_array($parameters[0]) && reset($parameters[0]) === '1700000000000-0'
                    ? [array_key_first($parameters[0]) => ['1700000000001-0' => ['wake' => '1']]]
                    : [],
                default => 1,
            };
        }
    };
    app()->instance(RedisFactory::class, new class($fakeRedisConn) implements RedisFactory
    {
        public function __construct(private RedisConnection $conn) {}

        public function connection($name = null)
        {
            return $this->conn;
        }
    });

    app()->forgetScopedInstances();
    config()->set('vaulter-ai.chat.wakeup_transport', 'redis_streams');
    expect(app(WakeupTransport::class))->toBeInstanceOf(RedisStreamsWakeupTransport::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $wakeup = app(ChatEventWakeup::class);
    $wakeup->notify('sess-redis-1');
    $waiter = $wakeup->subscribe('sess-redis-1');
    expect($waiter(5))->toBeTrue()->and($waiter(5))->toBeTrue();
    $streamKey = 'vaulter:ai:wakeup:vaulter_ai_'.substr(hash('sha256', 'v_ai_chat_sessions:sess-redis-1'), 0, 48);
    expect($redisCalls)->toBe([
        ['method' => 'xadd', 'params' => [$streamKey, '*', ['session_id' => 'sess-redis-1', 'wake' => '1'], 1000, true]],
        ['method' => 'expire', 'params' => [$streamKey, 3600]],
        ['method' => 'xrevrange', 'params' => [$streamKey, '+', '-', 1]],
        ['method' => 'xread', 'params' => [[$streamKey => '1700000000000-0'], 1, 5]],
        ['method' => 'xread', 'params' => [[$streamKey => '1700000000001-0'], 1, 5]],
    ]);
    foreach (DB::getQueryLog() as $entry) {
        $sql = strtolower((string) ($entry['query'] ?? ''));
        expect($sql)->not->toContain('pg_notify')
            ->and($sql)->not->toContain('listen ');
    }

    // 3. BroadcastWakeupTransport uses Event + Broadcaster and zero PG LISTEN/NOTIFY.
    $broadcastEvents = [];
    Event::listen('vaulter.ai.chat.wakeup', static function (array $payload) use (&$broadcastEvents): void {
        $broadcastEvents[] = $payload;
    });
    $channelCalls = [];
    app()->instance(BroadcastFactory::class, new class($channelCalls) implements BroadcastFactory
    {
        /** @param list<array{channels: list<string>, event: string, payload: array<string, mixed>}> $calls */
        public function __construct(private array &$calls) {}

        public function connection($name = null): Broadcaster
        {
            $calls = &$this->calls;

            return new class($calls) implements Broadcaster
            {
                /** @param list<array{channels: list<string>, event: string, payload: array<string, mixed>}> $calls */
                public function __construct(private array &$calls) {}

                public function auth($request): mixed
                {
                    return null;
                }

                public function validAuthenticationResponse($request, $result): mixed
                {
                    return null;
                }

                public function broadcast(array $channels, $event, array $payload = []): void
                {
                    $this->calls[] = ['channels' => array_values($channels), 'event' => (string) $event, 'payload' => $payload];
                }
            };
        }
    });

    app()->forgetScopedInstances();
    config()->set('vaulter-ai.chat.wakeup_transport', 'broadcast');
    expect(app(WakeupTransport::class))->toBeInstanceOf(BroadcastWakeupTransport::class);

    DB::flushQueryLog();
    $broadcastWakeup = app(ChatEventWakeup::class);
    $broadcastWakeup->notify('sess-broadcast-1');
    $broadcastWait = $broadcastWakeup->subscribe('sess-broadcast-1');
    $channel = 'vaulter_ai_'.substr(hash('sha256', 'v_ai_chat_sessions:sess-broadcast-1'), 0, 48);
    expect($broadcastWait(5))->toBeTrue()
        ->and($broadcastEvents)->toBe([['channel' => $channel]])
        ->and($channelCalls)->toBe([[
            'channels' => ['private-'.$channel],
            'event' => 'vaulter.ai.chat.wakeup',
            'payload' => ['channel' => $channel],
        ]]);
    foreach (DB::getQueryLog() as $entry) {
        $sql = strtolower((string) ($entry['query'] ?? ''));
        expect($sql)->not->toContain('pg_notify')
            ->and($sql)->not->toContain('listen ');
    }

    // 4. CursorPollWakeupTransport never issues PG LISTEN/NOTIFY even on subscribe/notify.
    app()->forgetScopedInstances();
    config()->set('vaulter-ai.chat.wakeup_transport', 'cursor_poll');
    expect(app(WakeupTransport::class))->toBeInstanceOf(CursorPollWakeupTransport::class);

    DB::flushQueryLog();
    $cursorWakeup = app(ChatEventWakeup::class);
    $cursorWakeup->notify('sess-cursor-1');
    expect($cursorWakeup->subscribe('sess-cursor-1')(5))->toBeTrue();
    foreach (DB::getQueryLog() as $entry) {
        $sql = strtolower((string) ($entry['query'] ?? ''));
        expect($sql)->not->toContain('pg_notify')
            ->and($sql)->not->toContain('listen ');
    }
    DB::disableQueryLog();
});

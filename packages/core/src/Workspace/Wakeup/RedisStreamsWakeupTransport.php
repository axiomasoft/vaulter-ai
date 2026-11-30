<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace\Wakeup;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Connection as RedisConnection;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\PredisConnection;
use Stringable;
use Throwable;
use Vaulter\Ai\Core\Contracts\WakeupTransport;
use Vaulter\Ai\Core\Http\IdlePollBackoff;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;

/**
 * Wakeup transport writing short-lived wakeup entries to Redis Streams instead of PG LISTEN/NOTIFY.
 */
final class RedisStreamsWakeupTransport implements WakeupTransport
{
    public function __construct(
        private readonly OfficeDatabase $db,
        private readonly ConfigRepository $config,
        private readonly Container $container,
    ) {}

    public function publish(string $sessionId): void
    {
        $streamKey = $this->streamKey($sessionId);
        $maxLen = $this->maxLen();
        $ttl = $this->ttlSeconds();

        $this->db->afterCommit(function () use ($streamKey, $sessionId, $maxLen, $ttl): void {
            $connection = $this->redisConnection();
            if ($connection === null) {
                return;
            }

            try {
                if ($connection instanceof PredisConnection) {
                    $key = $this->predisKey($connection, $streamKey);
                    $connection->command('executeRaw', [['XADD', $key, 'MAXLEN', '~', $maxLen, '*', 'session_id', $sessionId, 'wake', '1']]);
                    $connection->command('executeRaw', [['EXPIRE', $key, $ttl]]);

                    return;
                }

                $connection->command('xadd', [$streamKey, '*', ['session_id' => $sessionId, 'wake' => '1'], $maxLen, true]);
                $connection->command('expire', [$streamKey, $ttl]);
            } catch (Throwable) {
                // Database cursor replay remains authoritative if Redis is temporarily unreachable.
            }
        });
    }

    /** @return Closure(int): bool */
    public function subscribe(string $sessionId): Closure
    {
        $streamKey = $this->streamKey($sessionId);
        $backoff = new IdlePollBackoff;
        $lastId = '0-0';

        $connection = $this->redisConnection();
        if ($connection !== null) {
            try {
                $latest = $connection instanceof PredisConnection
                    ? $connection->command('executeRaw', [['XREVRANGE', $this->predisKey($connection, $streamKey), '+', '-', 'COUNT', 1]])
                    : $connection->command('xrevrange', [$streamKey, '+', '-', 1]);
                $lastId = self::entryId($latest) ?? $lastId;
            } catch (Throwable) {
                // Start at the beginning if the stream head could not be read.
            }
        }

        return function (int $timeout) use (&$lastId, $streamKey, $backoff): bool {
            $conn = $this->redisConnection();
            if ($conn !== null) {
                try {
                    $block = max(1, $timeout);
                    if ($conn instanceof PredisConnection) {
                        $key = $this->predisKey($conn, $streamKey);
                        $reply = $conn->command('executeRaw', [['XREAD', 'COUNT', 1, 'BLOCK', $block, 'STREAMS', $key, $lastId]]);
                        $entries = null;
                        if (is_array($reply)) {
                            $first = $reply[0] ?? null;
                            $entries = $reply[$key] ?? (is_array($first) ? ($first[1] ?? null) : null);
                        }
                    } else {
                        $reply = $conn->command('xread', [[$streamKey => $lastId], 1, $block]);
                        $entries = is_array($reply) && $reply !== [] ? reset($reply) : null;
                    }

                    $nextId = self::entryId($entries);
                    if ($nextId !== null) {
                        $lastId = $nextId;
                    }

                    // Recheck the database after a timeout in case a publish failed after commit.
                    return true;
                } catch (Throwable) {
                    // Fall through to bounded backoff poll on transient Redis error.
                }
            }

            usleep(min(max($timeout, 1) * 1000, $backoff->after(0)));

            return true;
        };
    }

    private static function entryId(mixed $entries): ?string
    {
        if (! is_array($entries) || $entries === []) {
            return null;
        }

        $key = array_key_first($entries);
        if (is_string($key)) {
            return $key;
        }

        $entry = $entries[$key];

        return is_array($entry) && is_string($entry[0] ?? null) ? $entry[0] : null;
    }

    private function predisKey(PredisConnection $connection, string $streamKey): string
    {
        // Predis raw commands take physical keys, including Laravel's configured prefix.
        $options = $connection->command('getOptions');
        $prefix = is_object($options) ? ($options->prefix ?? null) : null;

        return ($prefix instanceof Stringable ? (string) $prefix : '').$streamKey;
    }

    private function streamKey(string $sessionId): string
    {
        $prefix = $this->config->get('vaulter-ai.chat.wakeup.stream_prefix', 'vaulter:ai:wakeup:');
        $normalized = is_string($prefix) && $prefix !== '' ? $prefix : 'vaulter:ai:wakeup:';

        return $normalized.WakeupChannel::forSession($this->db, $sessionId);
    }

    private function maxLen(): int
    {
        $raw = $this->config->get('vaulter-ai.chat.wakeup.stream_maxlen', 1000);

        return is_int($raw) && $raw > 0 ? $raw : 1000;
    }

    private function ttlSeconds(): int
    {
        $raw = $this->config->get('vaulter-ai.chat.wakeup.stream_ttl_seconds', 3600);

        return is_int($raw) && $raw > 0 ? $raw : 3600;
    }

    private function redisConnection(): ?RedisConnection
    {
        if (! interface_exists(RedisFactory::class) || ! $this->container->bound(RedisFactory::class)) {
            return null;
        }

        try {
            $factory = $this->container->make(RedisFactory::class);
            $name = $this->config->get('vaulter-ai.chat.wakeup.redis_connection');

            return $factory->connection(is_string($name) && $name !== '' ? $name : null);
        } catch (Throwable) {
            return null;
        }
    }
}

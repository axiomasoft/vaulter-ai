<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\MeteredRunDelegationStore;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\RunDelegation;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/** Opt-in adapter. Configure one shared lock-capable cache for all workers. */
final readonly class CacheRunDelegations implements MeteredRunDelegationStore
{
    public function __construct(private Repository $cache, private Clock $clock) {}

    /** @param array<string,mixed> $claims */
    public function issue(string $tenantId, string $runId, CallContext $initiator, int $ttlSeconds = 900, array $claims = []): RunDelegation
    {
        $limit = $claims['max_calls'] ?? null;
        if ($tenantId !== $initiator->tenantId || $runId === '' || $ttlSeconds < 1 || $ttlSeconds > 900
            || ! is_int($limit) || $limit < 1 || isset($initiator->attributes['office_run_id'])
            || ($initiator->attributes['office_subagent'] ?? false) === true) {
            throw OfficeException::invalidInput();
        }
        $now = $this->clock->now();
        $role = $initiator->attributes['active_role_id'] ?? null;
        $grant = new RunDelegation(
            (string) Str::uuid7(), $tenantId, $runId, $initiator->effectiveSubject,
            $now->format(DATE_ATOM), $now->modify("+{$ttlSeconds} seconds")->format(DATE_ATOM),
            is_string($role) ? $role : null,
            [
                'project_scope' => $initiator->projectScope,
                'profile' => $initiator->profile,
                'policy_revision' => $initiator->policyRevision,
                'drive_id' => $initiator->driveId,
            ] + $claims,
        );
        $key = self::key($tenantId, $runId);
        $this->locked($key, function () use ($key, $grant, $limit, $ttlSeconds): bool {
            if (! $this->cache->add($key, ['grant' => $grant, 'remaining' => $limit], $ttlSeconds)) {
                throw OfficeException::scopeChanged();
            }

            return true;
        });

        return $grant;
    }

    public function resolve(string $tenantId, string $runId): ?RunDelegation
    {
        $row = $this->cache->get(self::key($tenantId, $runId));
        $grant = is_array($row) ? ($row['grant'] ?? null) : null;

        return $grant instanceof RunDelegation && new DateTimeImmutable($grant->expiresAt) > $this->clock->now() ? $grant : null;
    }

    public function consume(RunDelegation $grant): bool
    {
        $key = self::key($grant->tenantId, $grant->runId);

        return $this->locked($key, function () use ($grant, $key): bool {
            $row = $this->cache->get($key);
            $remaining = is_array($row) ? ($row['remaining'] ?? null) : null;
            $stored = is_array($row) ? ($row['grant'] ?? null) : null;
            $now = $this->clock->now();
            $expires = new DateTimeImmutable($grant->expiresAt);
            if (! $stored instanceof RunDelegation || $stored->delegationId !== $grant->delegationId
                || ! is_int($remaining) || $remaining < 1 || $expires <= $now) {
                return false;
            }

            $ttl = max(1, $expires->getTimestamp() - $now->getTimestamp());

            return $this->cache->put($key, ['grant' => $stored, 'remaining' => $remaining - 1], $ttl);
        });
    }

    public function revoke(string $tenantId, string $runId): void
    {
        $key = self::key($tenantId, $runId);
        $this->locked($key, fn (): bool => $this->cache->forget($key));
    }

    /** @param Closure():bool $callback */
    private function locked(string $key, Closure $callback): bool
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            throw OfficeException::temporarilyUnavailable();
        }

        return $store->lock($key.'.lock', 10)->block(3, $callback) === true;
    }

    private static function key(string $tenantId, string $runId): string
    {
        return 'office:delegation:'.hash('sha256', json_encode([$tenantId, $runId], JSON_THROW_ON_ERROR));
    }
}

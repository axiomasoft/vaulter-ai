<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/** Limits belong to the run, including worker retries and time spent waiting for approval. */
final readonly class RunControls
{
    private const array LIMITS = ['max_run_steps', 'max_run_reads', 'max_run_seconds', 'run_context_ttl_seconds'];

    public function __construct(
        private OfficeDatabase $db,
        private Repository $config,
        private Clock $clock,
    ) {}

    /** @return array<string, mixed> */
    private function profile(CallContext $context): array
    {
        $profiles = $this->config->get('vaulter-ai.profiles');
        $profile = is_array($profiles) ? ($profiles[$context->profile] ?? null) : null;
        if (! is_array($profile)) {
            return [];
        }
        $normalized = [];
        foreach ($profile as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /** @return array<string, string> */
    public function initial(CallContext $context, DateTimeImmutable $now, ?int $ttl): array
    {
        $profile = $this->profile($context);
        $limits = [];
        foreach (self::LIMITS as $field) {
            $value = $profile[$field] ?? null;
            if ($value !== null) {
                if (! is_int($value) || $value < ($field === 'max_run_reads' ? 0 : 1) || $value > 2147483647) {
                    throw OfficeException::invalidInput("Invalid {$field}.");
                }
                $limits[$field] = $value;
            }
        }
        $seconds = $limits['run_context_ttl_seconds'] ?? $this->retentionSeconds('run_context_seconds', 604800);
        $ttl = min($ttl ?? $seconds, $seconds);
        $expiry = ['context_until' => $this->db->utcTimestamp($now->modify("+{$ttl} seconds"))];
        if ($limits === []) {
            return $expiry;
        }
        $executor = $profile['executor'] ?? 'laravel-ai';
        if (! is_string($executor) || preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $executor) !== 1) {
            throw OfficeException::invalidInput('Invalid executor key.');
        }

        return $expiry + [
            'run_controls' => json_encode([
                'profile' => $context->profile, 'executor' => $executor, 'steps' => 0, 'reads' => 0,
                'stopped' => null, 'limits' => $limits,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    public function retentionSeconds(string $key, int $default): int
    {
        $seconds = $this->config->get('vaulter-ai.retention.'.$key, $default);
        if (! is_int($seconds) || $seconds < 1 || $seconds > 2147483647) {
            throw OfficeException::invalidInput("Invalid retention.{$key}.");
        }

        return $seconds;
    }

    public function retention(CallContext $context, int $requested): int
    {
        $ttl = $this->profile($context)['run_context_ttl_seconds'] ?? null;
        if ($ttl !== null && (! is_int($ttl) || $ttl < 1 || $ttl > 2147483647)) {
            throw OfficeException::invalidInput('Invalid run_context_ttl_seconds.');
        }

        return min($requested, $ttl ?? $requested);
    }

    /** @return array{profile:string,executor:string,steps:int,reads:int,stopped:?string,limits:array<string,int>,usage?:mixed}|null */
    public function decode(object $row): ?array
    {
        $raw = QueryRecord::raw($row, 'run_controls');
        if ($raw === null) {
            return null;
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data) || ! is_string($data['profile'] ?? null) || ! is_string($data['executor'] ?? null)
            || ! is_int($data['steps'] ?? null) || ! is_int($data['reads'] ?? null)
            || $data['steps'] < 0 || $data['reads'] < 0 || ! array_key_exists('stopped', $data)
            || ! in_array($data['stopped'], [...self::LIMITS, 'budget_exceeded', null], true)
            || ! is_array($data['limits'] ?? null) || $data['limits'] === []) {
            throw OfficeException::scopeChanged();
        }
        foreach ($data['limits'] as $name => $value) {
            if (! in_array($name, self::LIMITS, true) || ! is_int($value) || $value < 0) {
                throw OfficeException::scopeChanged();
            }
        }

        return $data;
    }

    /** The caller already holds a scoped row lock. Return the denial to commit its reason before throwing. */
    public function admitLocked(CallContext $context, object $row, OfficeOperation $operation): ?string
    {
        $data = $this->decode($row);
        if ($data === null) {
            return null;
        }
        if ($data['profile'] !== $context->profile || ! in_array(QueryRecord::str($row, 'state'), Runs::ACTIVE_STATES, true)
            || QueryRecord::bool($row, 'cancel_requested')) {
            throw OfficeException::resourceUnavailable();
        }
        if ($data['stopped'] !== null) {
            return $data['stopped'];
        }
        $limits = $data['limits'];
        $read = in_array($operation, [OfficeOperation::Read, OfficeOperation::Search], true);
        $reason = match (true) {
            $this->remaining($row) === 0 => $this->expiryReason($row),
            $data['steps'] >= ($limits['max_run_steps'] ?? PHP_INT_MAX) => 'max_run_steps',
            $read && $data['reads'] >= ($limits['max_run_reads'] ?? PHP_INT_MAX) => 'max_run_reads',
            default => null,
        };
        if ($reason === null) {
            $data['steps']++;
            $data['reads'] += (int) $read;
        }
        $data['stopped'] = $reason;
        $this->db->query('ai_runs')->where('run_id', QueryRecord::str($row, 'run_id'))->update([
            'run_controls' => json_encode($data, JSON_THROW_ON_ERROR),
        ]);

        return $reason;
    }

    public function expiryReason(object $row): string
    {
        $until = $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'context_until'));

        return $until !== null && $until <= $this->db->clockNow($this->clock) ? 'run_context_ttl_seconds' : 'max_run_seconds';
    }

    public function remaining(object $row): ?int
    {
        $data = $this->decode($row);
        if ($data === null) {
            return null;
        }
        if ($data['stopped'] !== null) {
            return 0;
        }
        $created = $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'created_at')) ?? throw OfficeException::scopeChanged();
        $until = $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'context_until')) ?? throw OfficeException::scopeChanged();
        $deadline = min($until->getTimestamp(), $created->getTimestamp() + ($data['limits']['max_run_seconds'] ?? 2147483647));

        return max(0, $deadline - $this->db->clockNow($this->clock)->getTimestamp());
    }

    /** Record a refusal after a tool-request transaction has rolled back. */
    public function stopLocked(object $row, string $reason): void
    {
        $data = $this->decode($row);
        if ($data === null || $data['stopped'] !== null) {
            return;
        }
        $data['stopped'] = in_array($reason, self::LIMITS, true) ? $reason : 'budget_exceeded';
        $this->db->query('ai_runs')->where('run_id', QueryRecord::str($row, 'run_id'))->update([
            'run_controls' => json_encode($data, JSON_THROW_ON_ERROR),
        ]);
    }
}

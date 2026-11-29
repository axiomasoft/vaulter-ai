<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Data;

use InvalidArgumentException;

/**
 * Immutable completion contract persisted on v_ai_runs (`legacy` or `require_verified@1`).
 */
final readonly class RunCompletionContract
{
    public const string LEGACY = 'legacy';

    public const string REQUIRE_VERIFIED_V1 = 'require_verified@1';

    public function __construct(
        public string $name,
        public ?int $targetCount = null,
        public ?string $targetHash = null,
        public bool $corrupted = false,
    ) {
        if ($corrupted) {
            return;
        }
        if ($name === self::LEGACY) {
            if ($targetCount !== null || $targetHash !== null) {
                throw new InvalidArgumentException('Legacy completion contract cannot specify targetCount or targetHash.');
            }

            return;
        }

        if ($name === self::REQUIRE_VERIFIED_V1) {
            if ($targetCount === null || $targetCount < 1) {
                throw new InvalidArgumentException('require_verified@1 requires targetCount >= 1.');
            }
            if ($targetHash === null || preg_match('/^[0-9a-f]{64}$/', $targetHash) !== 1) {
                throw new InvalidArgumentException('require_verified@1 requires a 64-character lowercase hex SHA-256 targetHash.');
            }

            return;
        }

        throw new InvalidArgumentException("Unknown run completion contract [{$name}].");
    }

    public static function legacy(): self
    {
        return new self(self::LEGACY);
    }

    public static function fromPersisted(?string $name, ?int $targetCount, ?string $targetHash): self
    {
        $resolved = $name ?? self::LEGACY;
        try {
            return new self($resolved, $targetCount, $targetHash);
        } catch (InvalidArgumentException) {
            return new self($resolved, $targetCount, $targetHash, corrupted: true);
        }
    }

    /**
     * @param  list<string>  $resourceIds
     */
    public static function requireVerified(array $resourceIds): self
    {
        [$count, $hash] = self::canonicalTargetFingerprint($resourceIds);

        return new self(self::REQUIRE_VERIFIED_V1, $count, $hash);
    }

    /**
     * @param  list<string>  $resourceIds
     * @return array{0: int, 1: string}
     */
    public static function canonicalTargetFingerprint(array $resourceIds): array
    {
        $unique = array_values(array_unique(array_filter(
            $resourceIds,
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        )));
        sort($unique, SORT_STRING);

        $hash = hash(
            'sha256',
            json_encode($unique, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        return [count($unique), $hash];
    }

    /**
     * @param  list<string>  $resourceIds
     */
    public function matchesTargets(array $resourceIds): bool
    {
        if ($this->name !== self::REQUIRE_VERIFIED_V1 || $this->targetCount === null || $this->targetHash === null) {
            return false;
        }

        [$count, $hash] = self::canonicalTargetFingerprint($resourceIds);

        return $count === $this->targetCount && hash_equals($this->targetHash, $hash);
    }
}

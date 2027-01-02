<?php

declare(strict_types=1);

namespace Vaulter\Ai\Drive;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Persistence\DefaultTransactionRunner;
use Vaulter\Ai\Core\Persistence\TransactionTenant;
use Vaulter\Database\VaulterDatabase;

/** @internal Shared by Documents and Sheets. Only the exact Vaulter connection shares its transaction state. */
final readonly class VaulterTransactionRunner implements TransactionRunner
{
    public function __construct(
        private VaulterDatabase $database,
        private Container $app,
    ) {}

    public function run(Connection $connection, Closure $callback, ?string $tenantId = null, int $attempts = 3): mixed
    {
        if ($connection !== $this->database->connection()) {
            return $this->app->make(DefaultTransactionRunner::class)->run($connection, $callback, $tenantId, $attempts);
        }

        return $this->database->transaction(static function (Connection $connection) use ($callback, $tenantId): mixed {
            TransactionTenant::apply($connection, $tenantId);

            return $callback($connection);
        }, $attempts);
    }

    public function afterCommit(Connection $connection, Closure $callback): void
    {
        if ($connection !== $this->database->connection()) {
            $this->app->make(DefaultTransactionRunner::class)->afterCommit($connection, $callback);

            return;
        }

        $this->database->afterCommit($callback);
    }
}

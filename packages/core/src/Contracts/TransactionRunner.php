<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Use the supplied connection for every attempt. On PostgreSQL, apply any
 * explicit non-empty Office tenant ID locally to the transaction and check
 * deferred constraints before the outer commit. Discard after-commit callbacks
 * from rolled-back or retried attempts.
 *
 * Documents and Sheets delegate to VaulterDatabase on its connection. For
 * hosts without vaulter-core or a separate Office writer, DefaultTransactionRunner
 * uses Laravel's concurrency retries up to $attempts and cleans up both PDO
 * and Laravel's transaction manager after a failed commit (Laravel #61964).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TransactionRunner
{
    /**
     * @template TReturn
     *
     * @param  Closure(Connection): TReturn  $callback
     * @param  int<1, max>  $attempts
     * @return TReturn
     */
    public function run(Connection $connection, Closure $callback, ?string $tenantId = null, int $attempts = 3): mixed;

    /**
     * Register a callback to run only once the outermost transaction commits cleanly.
     *
     * @param  Closure(): void  $callback
     */
    public function afterCommit(Connection $connection, Closure $callback): void;
}

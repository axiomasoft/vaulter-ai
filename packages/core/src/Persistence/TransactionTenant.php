<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Illuminate\Database\Connection;

/** An explicit Office tenant can be supplied even when Vaulter RLS is disabled. */
final class TransactionTenant
{
    public static function apply(Connection $connection, ?string $tenantId): void
    {
        if ($tenantId !== null && $tenantId !== '' && $connection->getDriverName() === 'pgsql') {
            $connection->select("SELECT set_config('vaulter.tenant_id', ?, true)", [$tenantId]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Providers;

use Vaulter\Contracts\Tenancy\TenantResolver;

final class StandReviewTenant implements TenantResolver
{
    public function current(): int
    {
        return 61;
    }
}

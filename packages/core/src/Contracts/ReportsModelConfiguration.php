<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\HostProfile;

interface ReportsModelConfiguration
{
    /** Null when the model is managed externally. */
    public function modelConfigured(HostProfile $profile): ?bool;
}

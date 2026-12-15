<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\EstimateEvidence;

interface EstimateSource
{
    /**
     * Re-resolve both named checkpoints using the actor's current access.
     *
     * @param  array<string,mixed>  $selector
     */
    public function compare(CallContext $context, array $selector): EstimateEvidence;
}

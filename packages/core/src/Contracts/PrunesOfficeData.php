<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Illuminate\Database\Query\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Ai\Core\Persistence\PruneBatch;

/** Tag implementations with self::TAG to participate in the office:prune-data transaction. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PrunesOfficeData
{
    public const string TAG = 'office.prune_data';

    /** Select proposal IDs whose proposals and payloads must survive this pass. */
    public function protectedProposalIds(): ?Builder;

    /**
     * Return the number of records pruned or previewed, excluding cascades.
     *
     * $remainingProposals selects the proposals that survive this pass, including during a dry run.
     */
    public function prune(PruneBatch $batch, Builder $remainingProposals): int;
}

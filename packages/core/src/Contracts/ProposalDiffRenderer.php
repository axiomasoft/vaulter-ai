<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\StoredProposal;

/**
 * Pluggable renderer reconstructing a structured human-review diff payload for a stored proposal.
 */
interface ProposalDiffRenderer
{
    public function supports(StoredProposal $proposal): bool;

    /**
     * @return array<string, mixed>
     */
    public function render(StoredProposal $proposal): array;
}

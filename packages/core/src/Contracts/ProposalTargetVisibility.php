<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;

interface ProposalTargetVisibility
{
    /** Check the current viewer before rendering a stored proposal. */
    public function canView(CallContext $viewer, ResourceEntry $resource, StoredProposal $proposal): bool;
}

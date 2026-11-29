<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

/** The prepare notifications from this port only persist state on the Office connection. */
interface TransactionalProposalSuggestions extends ProposalSuggestionPort {}

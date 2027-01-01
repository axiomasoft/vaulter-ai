<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Read;

use Vaulter\Ai\Board\Contracts\BoardSource;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Read\HostSearchCitations;

/**
 * Supplies normalized `board_node` search match citations for authorized boards.
 */
final readonly class BoardCitations extends HostSearchCitations
{
    public function __construct(?BoardSource $source = null)
    {
        parent::__construct(
            search: $source instanceof BoardSource ? $source->searchCitations(...) : null,
            resourceType: ResourceType::Board,
            kind: 'board_node',
            idField: 'node_id',
            optionalField: 'frame_id',
        );
    }
}

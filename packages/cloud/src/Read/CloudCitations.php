<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Read;

use Vaulter\Ai\Cloud\Contracts\CloudSource;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Read\HostSearchCitations;

/**
 * Supplies normalized `cloud_node` search match citations for authorized Cloud drives/folders.
 */
final readonly class CloudCitations extends HostSearchCitations
{
    public function __construct(?CloudSource $source = null)
    {
        parent::__construct(
            search: $source instanceof CloudSource ? $source->searchCitations(...) : null,
            resourceType: ResourceType::Cloud,
            kind: 'cloud_node',
            idField: 'node_id',
            optionalField: 'path',
            optionalFieldLimit: 1024,
        );
    }
}

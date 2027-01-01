<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Read;

use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Read\HostSearchCitations;
use Vaulter\Ai\Slides\Contracts\SlidesSource;

/**
 * Supplies normalized `slides_slide` search match citations for authorized presentations.
 */
final readonly class SlidesCitations extends HostSearchCitations
{
    public function __construct(?SlidesSource $source = null)
    {
        parent::__construct(
            search: $source instanceof SlidesSource ? $source->searchCitations(...) : null,
            resourceType: ResourceType::Slides,
            kind: 'slides_slide',
            idField: 'slide_id',
            optionalField: 'shape_id',
        );
    }
}

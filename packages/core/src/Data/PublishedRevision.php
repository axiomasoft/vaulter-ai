<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Data;

/** Public title and immutable Documents revision chosen by the host. */
final readonly class PublishedRevision
{
    public function __construct(
        public string $nodeId,
        public string $revisionId,
        public string $title,
    ) {}
}

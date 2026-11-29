<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Data;

/** Identity assembled by OwnerRoutes from a persisted route and its stored proposal. */
final readonly class BoundOwnerRoute
{
    public function __construct(
        public OwnerRoute $route,
        public string $tenantId,
        public string $projectScope,
        public string $initiatorSubject,
        public string $documentId,
        public int $generation,
        public string $planDigest,
    ) {}
}

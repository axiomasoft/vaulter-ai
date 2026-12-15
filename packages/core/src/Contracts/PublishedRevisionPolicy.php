<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\PublishedRevision;

/** Host authority for approved copies. A checkpoint alone is never evidence of release. */
interface PublishedRevisionPolicy extends PublicationVisibilityPolicy
{
    /** Candidate node IDs only. The index may lag and must never supply content or ACLs.
     *
     * @return iterable<string>
     */
    public function publicationCandidates(CallContext $context, string $driveId, string $query): iterable;

    /** Return the current release for this audience from the authoritative publication record. */
    public function publication(CallContext $context, string $driveId, string $nodeId): ?PublishedRevision;
}

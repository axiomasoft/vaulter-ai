<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\PublishedRevision;

/** Host-issued editions with an independent audience and no reader access to Drive nodes. */
interface PublishedEditionPolicy extends PublishedRevisionPolicy
{
    /**
     * Authorize the current viewer and load the exact edition through the publisher.
     * The edition ID must be immutable and must never be reused after withdrawal.
     *
     * @return array{id:string,content:array<string,mixed>,attachment:bool}|null
     */
    public function readEdition(CallContext $context, string $driveId, PublishedRevision $edition): ?array;
}

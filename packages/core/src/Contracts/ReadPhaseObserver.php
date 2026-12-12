<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Contracts;

/** Optional local timing probe. Never receives selectors, document contents or credentials. */
interface ReadPhaseObserver
{
    /** Finish the previous interval and start the named phase, or close the trace with null. */
    public function phase(?string $name): void;
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Read;

use Vaulter\Drive\Contracts\DriveExtension;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Contracts\WorkbookSemanticReferenceReader;

/** @internal Resolve the named revision with the actor attached to the Drive handle. */
final readonly class DriveEstimateSnapshots implements DriveExtension
{
    public function __construct(private DriveContext $context, private WorkbookSemanticReferenceReader $references) {}

    /**
     * @param  list<string>  $rows
     * @param  list<string>  $columns
     * @return array<string,mixed>
     */
    public function read(string $id, string $table, array $rows, array $columns, string $revision): array
    {
        return $this->references->snapshotReference($this->context, $id, $table, $rows, $columns, $revision);
    }
}

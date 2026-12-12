<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Data;

/** Server-generated comparison. The public comment request retains the v1 sheet_ref shape. */
final readonly class EstimateEvidence
{
    /** @param array<string,mixed> $citation */
    public function __construct(
        public string $body,
        public array $citation,
    ) {}

    /** @return array<string,mixed> */
    public function wireCitation(): array
    {
        return array_intersect_key($this->citation, array_flip([
            'kind', 'resource_id', 'sheet_id', 'table_id', 'row_id', 'column_id', 'revision_marker', 'display_value',
        ]));
    }
}

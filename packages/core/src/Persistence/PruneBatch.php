<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Illuminate\Database\Query\Builder;

/** The same cutoff, per-table limit and preview mode apply to every participating package. */
final readonly class PruneBatch
{
    public function __construct(
        public string $stamp,
        public int $limit,
        public bool $dryRun,
    ) {}

    public function delete(Builder $query, string $id, string $order): int
    {
        $batch = (clone $query)->select($id)->orderBy($order)->limit($this->limit);
        if ($order !== $id) {
            $batch->orderBy($id);
        }

        $query->whereIn($id, $batch);

        return $this->dryRun ? $query->count() : $query->delete();
    }
}

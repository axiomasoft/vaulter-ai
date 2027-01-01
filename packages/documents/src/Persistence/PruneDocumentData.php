<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Persistence;

use Illuminate\Database\Query\Builder;
use Vaulter\Ai\Core\Contracts\PrunesOfficeData;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\PruneBatch;
use Vaulter\Ai\Documents\Suggestions\OfficeReviewNotifications;
use Vaulter\Configuration\DatabaseOptions;

final readonly class PruneDocumentData implements PrunesOfficeData
{
    public function __construct(
        private OfficeDatabase $db,
        private DatabaseOptions $tables,
    ) {}

    public function protectedProposalIds(): ?Builder
    {
        if (! $this->db->connection()->getSchemaBuilder()->hasTable($this->db->table(OfficeReviewNotifications::TABLE))) {
            return null;
        }

        return $this->db->query(OfficeReviewNotifications::TABLE)->select('proposal_id')->where(static function (Builder $query): void {
            $query->whereIn('phase', ['prepared', 'approved'])->orWhereColumn('delivered_version', '<', 'source_version');
        });
    }

    public function prune(PruneBatch $batch, Builder $remainingProposals): int
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        $total = 0;
        if ($schema->hasTable($this->db->table('ai_review_backfills'))) {
            // Projections cascade on proposal deletion. Checkpoints have only a logical tenant key.
            $tenants = $remainingProposals->select('tenant_id');
            $orphaned = $this->db->query('ai_review_backfills')->whereNotIn('tenant_id', $tenants);
            $total += $batch->delete($orphaned, 'tenant_id', 'tenant_id');
        }

        $evidence = $this->tables->table('ai_text_command_evidence');
        if ($schema->hasTable($evidence)) {
            $expired = $this->db->connection()->table($evidence)->where('expires_at', '<=', $batch->stamp);
            $total += $batch->delete($expired, 'receipt_id', 'expires_at');
        }

        return $total;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Query\Builder;
use Override;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Ai\Core\Persistence\RunControls;

final class PruneOfficeData extends Command
{
    #[Override]
    protected $signature = 'office:prune-data {--limit=100 : Maximum expired records per table}';

    #[Override]
    protected $description = 'Prune expired Office data and retain command identity for reconciliation';

    public function handle(OfficeDatabase $db, Clock $clock, ConfigRepository $config, RunControls $controls): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('The limit must be between 1 and 1000.');

            return self::INVALID;
        }
        $stamp = $db->utcTimestamp($db->clockNow($clock));
        $total = $db->transaction(function () use ($db, $config, $stamp, $limit, $controls): int {
            $total = 0;
            $hasControls = $db->connection()->getSchemaBuilder()->hasColumn($db->table('ai_runs'), 'context_until');
            if ($hasControls) {
                $total += $this->pruneRunContext($db, $controls, $stamp, $limit);
            }
            foreach ([
                ['ai_read_tokens', 'token_hash', 'expires_at'],
                ['ai_search_pages', 'snapshot_id', 'expires_at'],
                ['ai_run_inputs', 'run_id', 'expires_at'],
                ['ai_chat_sessions', 'session_id', 'retention_until'],
            ] as [$table, $id, $expiry]) {
                $query = $db->query($table)->where($expiry, '<=', $stamp);
                if ($hasControls && $table === 'ai_run_inputs') {
                    // Metered inputs expire with their steps. An unresolved dispatch may still need both.
                    $query->whereNotIn('run_id', $db->query('ai_runs')->select('run_id')->whereNotNull('context_until'));
                }
                $total += $this->deleteBatch($query, $id, $expiry, $limit);
            }

            $proposals = $db->query('ai_proposals')->where('expires_at', '<=', $stamp);
            $activeDispatches = $db->query('ai_dispatches')->select('proposal_id')->whereIn('state', ['ready', 'leased']);
            if ($db->connection()->getSchemaBuilder()->hasTable($db->table('ai_review_projections'))) {
                $needed = $db->query('ai_review_projections')->select('proposal_id')->where(static function (Builder $query): void {
                    $query->whereIn('phase', ['prepared', 'approved'])->orWhereColumn('delivered_version', '<', 'source_version');
                });
                $proposals->whereNotIn('proposal_id', $needed);
            }
            $proposalIds = (clone $proposals)->select('proposal_id')->whereNotIn('proposal_id', $activeDispatches);
            $payloads = $db->query('ai_proposal_payloads')->whereIn('proposal_id', $proposalIds);
            $total += $this->deleteBatch($payloads, 'proposal_id', 'proposal_id', $limit);
            $unreferenced = (clone $proposals)
                ->whereNotIn('proposal_id', $db->query('ai_owner_routes')->select('proposal_id'))
                ->whereNotIn('proposal_id', $db->query('ai_tool_calls')->select('proposal_id')->whereNotNull('proposal_id'))
                ->whereNotIn('proposal_id', $db->query('ai_run_steps')->select('proposal_id')->whereNotNull('proposal_id'));
            $total += $this->deleteBatch($unreferenced, 'proposal_id', 'expires_at', $limit);

            if ($db->connection()->getSchemaBuilder()->hasTable($db->table('ai_review_backfills'))) {
                // Proposal deletion cascades to projections. Checkpoints have only a logical tenant key.
                $tenants = $db->query('ai_proposals')->select('tenant_id');
                $orphaned = $db->query('ai_review_backfills')->whereNotIn('tenant_id', $tenants);
                $total += $this->deleteBatch($orphaned, 'tenant_id', 'tenant_id', $limit);
            }

            $prefix = $config->get('vaulter.database.table_prefix', 'v_');
            $evidence = is_string($prefix) && preg_match('/\A[a-z][a-z0-9_]*_\z/', $prefix) === 1
                ? $prefix.'ai_text_command_evidence'
                : $db->table('ai_text_command_evidence');
            if ($db->connection()->getSchemaBuilder()->hasTable($evidence)) {
                $total += $this->deleteBatch($db->connection()->table($evidence)->where('expires_at', '<=', $stamp),
                    'receipt_id', 'expires_at', $limit);
            }

            return $total;
        });
        $this->info("Pruned {$total} expired records.");

        return self::SUCCESS;
    }

    private function pruneRunContext(OfficeDatabase $db, RunControls $controls, string $stamp, int $limit): int
    {
        // Never erase the only recovery payload for an unresolved owner dispatch.
        $dispatches = $db->query('ai_dispatches')->select('proposal_id')->whereIn('state', ['ready', 'leased']);
        $unsettled = $db->query('ai_run_steps')->select('run_id')
            ->where('operation', 'office.commit')->whereNull('receipt_id')
            ->where(static function (Builder $states): void {
                $states->whereIn('state', ['pending', 'dispatched'])
                    ->orWhere(static function (Builder $waiting): void {
                        $waiting->where('state', 'waiting')->where(static function (Builder $error): void {
                            $error->whereNull('safe_error')->orWhere('safe_error', '!=', 'approval_required');
                        });
                    });
            })->orWhereIn('proposal_id', $dispatches);
        $candidates = $db->query('ai_runs')->whereNull('context_pruned_at')->where('context_until', '<=', $stamp)
            ->whereNull('lease_token')->whereNotIn('run_id', $unsettled);
        if ($db->connection()->getSchemaBuilder()->hasTable($db->table('ai_tool_calls'))) {
            $candidates->whereNotIn('run_id', $db->query('ai_tool_calls')->select('run_id')->whereIn('proposal_id', $dispatches));
        }
        $locked = (clone $candidates)->orderBy('context_until')->orderBy('run_id')
            ->limit($limit)->lockForUpdate()->pluck('run_id');
        if ($locked->isEmpty()) {
            return 0;
        }
        // PostgreSQL may have waited for a step writer after taking the first statement's snapshot.
        // Re-evaluate both exclusion queries in a fresh statement while holding the run locks.
        $rows = $candidates->whereIn('run_id', $locked)->get();
        foreach ($rows as $row) {
            $id = QueryRecord::str($row, 'run_id');
            $changes = ['context_pruned_at' => $stamp];
            if (! in_array(QueryRecord::str($row, 'state'), ['completed', 'rejected'], true)) {
                $controls->stopLocked($row, 'run_context_ttl_seconds');
                $changes += ['state' => 'rejected', 'updated_at' => $stamp];
            }
            $db->query('ai_run_steps')->where('run_id', $id)->whereNotNull('key_id')->update([
                'key_id' => null, 'encrypted_resume_input' => null, 'encrypted_compact_result' => null,
            ]);
            $db->query('ai_run_inputs')->where('run_id', $id)->delete();
            $db->query('ai_runs')->where('run_id', $id)->update($changes);
        }

        return $rows->count();
    }

    private function deleteBatch(Builder $query, string $id, string $order, int $limit): int
    {
        $batch = (clone $query)->select($id)->orderBy($order)->limit($limit);
        if ($order !== $id) {
            $batch->orderBy($id);
        }

        return $query->whereIn($id, $batch)->delete();
    }
}

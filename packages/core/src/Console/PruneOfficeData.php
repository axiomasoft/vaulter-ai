<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Override;
use RuntimeException;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\PrunesOfficeData;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\PruneBatch;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Ai\Core\Persistence\RunControls;
use Vaulter\Ai\Core\Persistence\RunRetention;

final class PruneOfficeData extends Command
{
    #[Override]
    protected $signature = 'office:prune-data {--limit=100 : Maximum expired records per table} {--dry-run : Preview counts without writing}';

    #[Override]
    protected $description = 'Prune expired Office data and retain command identity for reconciliation';

    public function handle(OfficeDatabase $db, Clock $clock, Container $app, RunControls $controls): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('The limit must be between 1 and 1000.');

            return self::INVALID;
        }
        $now = $db->clockNow($clock);
        $stamp = $db->utcTimestamp($now);
        $batch = new PruneBatch($stamp, $limit, $this->option('dry-run'));
        $pruners = [];
        foreach ($app->tagged(PrunesOfficeData::TAG) as $pruner) {
            if ($pruner instanceof PrunesOfficeData) {
                $pruners[] = $pruner;
            }
        }

        $total = $db->transaction(function () use ($db, $pruners, $batch, $now, $stamp, $limit, $controls): int {
            $total = 0;
            $hasControls = $db->connection()->getSchemaBuilder()->hasColumn($db->table('ai_runs'), 'context_until');
            if ($hasControls) {
                $seconds = $controls->retentionSeconds('run_context_seconds', 604800);
                $due = $this->backfill($db, $seconds, $stamp, $limit);
                $contexts = $this->pruneRunContext($db, $controls, $stamp, $limit, $due);
                $this->info("Expired run contexts: {$contexts}");
                $total += $contexts;
            } else {
                $total += $batch->delete($db->query('ai_run_inputs')->where('expires_at', '<=', $stamp), 'run_id', 'expires_at');
            }
            foreach ([
                ['ai_read_tokens', 'token_hash', 'expires_at'],
                ['ai_search_pages', 'snapshot_id', 'expires_at'],
                ['ai_chat_sessions', 'session_id', 'retention_until'],
            ] as [$table, $id, $expiry]) {
                $query = $db->query($table)->where($expiry, '<=', $stamp);
                $total += $batch->delete($query, $id, $expiry);
            }

            $proposals = $db->query('ai_proposals')->where('expires_at', '<=', $stamp);
            $activeDispatches = $db->query('ai_dispatches')->select('proposal_id')->whereIn('state', ['ready', 'leased']);
            foreach ($pruners as $pruner) {
                $protected = $pruner->protectedProposalIds();
                if ($protected !== null) {
                    $proposals->whereNotIn('proposal_id', $protected);
                }
            }
            $proposalIds = (clone $proposals)->select('proposal_id')->whereNotIn('proposal_id', $activeDispatches);
            $payloads = $db->query('ai_proposal_payloads')->whereIn('proposal_id', $proposalIds);
            $total += $batch->delete($payloads, 'proposal_id', 'proposal_id');
            $unreferenced = (clone $proposals)
                ->whereNotIn('proposal_id', $db->query('ai_owner_routes')->select('proposal_id'))
                ->whereNotIn('proposal_id', $db->query('ai_tool_calls')->select('proposal_id')->whereNotNull('proposal_id'))
                ->whereNotIn('proposal_id', $db->query('ai_run_steps')->select('proposal_id')->whereNotNull('proposal_id'));
            $selected = (clone $unreferenced)->orderBy('expires_at')->orderBy('proposal_id')->limit($limit)->pluck('proposal_id');
            $total += $batch->dryRun ? $selected->count() : $unreferenced->whereIn('proposal_id', $selected)->delete();

            $remaining = $db->query('ai_proposals');
            if ($batch->dryRun) {
                $remaining->whereNotIn('proposal_id', $selected);
            }
            foreach ($pruners as $pruner) {
                $total += $pruner->prune($batch, clone $remaining);
            }

            if ($hasControls) {
                $ledger = $controls->retentionSeconds('run_ledger_seconds', 7776000);
                $cutoff = $db->utcTimestamp($now->modify("-{$ledger} seconds"));
                $total += $this->pruneLedger($db, $stamp, $cutoff, $limit);
            }

            return $total;
        });
        $this->info($this->option('dry-run') ? "Dry run: would prune {$total} expired records." : "Pruned {$total} expired records.");

        return self::SUCCESS;
    }

    /** @return list<string> Expired IDs, including simulated backfills in dry runs. */
    private function backfill(OfficeDatabase $db, int $seconds, string $stamp, int $limit): array
    {
        $rows = $db->query('ai_runs')->whereNull('context_until')->orderBy('created_at')->orderBy('run_id')
            ->limit($limit)->lockForUpdate()->get(['run_id', 'created_at']);
        $due = [];
        foreach ($rows as $row) {
            $created = $db->parseUtcTimestamp(QueryRecord::raw($row, 'created_at')) ?? throw new RuntimeException('Invalid run creation timestamp.');
            $until = $db->utcTimestamp($created->modify("+{$seconds} seconds"));
            $id = QueryRecord::str($row, 'run_id');
            if ($until <= $stamp) {
                $due[] = $id;
            }
            if (! $this->option('dry-run')) {
                $db->query('ai_runs')->where('run_id', $id)->update(['context_until' => $until]);
            }
        }
        $this->info("Run deadlines to backfill: {$rows->count()}");

        return $due;
    }

    /** @param list<string> $due */
    private function pruneRunContext(OfficeDatabase $db, RunControls $controls, string $stamp, int $limit, array $due): int
    {
        $expiredInputs = $db->query('ai_run_inputs')->select('run_id')->where('expires_at', '<=', $stamp);
        $candidates = RunRetention::settled($db)->whereNull('context_pruned_at')->whereNull('lease_token')
            ->where(static function (Builder $query) use ($stamp, $due, $expiredInputs): void {
                $query->where('context_until', '<=', $stamp)->orWhereIn('run_id', $due)->orWhereIn('run_id', $expiredInputs);
            });
        $locked = (clone $candidates)->orderBy('context_until')->orderBy('run_id')
            ->limit($limit)->lockForUpdate()->pluck('run_id');
        if ($locked->isEmpty()) {
            return 0;
        }
        // PostgreSQL may have waited for a step writer after taking the first statement's snapshot.
        // Re-evaluate both exclusion queries in a fresh statement while holding the run locks.
        $rows = $candidates->whereIn('run_id', $locked)->get();
        if ($this->option('dry-run')) {
            return $rows->count();
        }
        foreach ($rows as $row) {
            $id = QueryRecord::str($row, 'run_id');
            $changes = ['context_pruned_at' => $stamp];
            if (! in_array(QueryRecord::str($row, 'state'), ['completed', 'rejected'], true)) {
                $controls->stopLocked($row, 'run_context_ttl_seconds');
                $changes += ['state' => 'rejected', 'updated_at' => $stamp];
            }
            RunRetention::clearSteps($db->query('ai_run_steps')->where('run_id', $id));
            $db->query('ai_run_inputs')->where('run_id', $id)->delete();
            $db->query('ai_runs')->where('run_id', $id)->update($changes);
        }

        return $rows->count();
    }

    private function pruneLedger(OfficeDatabase $db, string $stamp, string $cutoff, int $limit): int
    {
        $candidates = RunRetention::settled($db)->whereIn('state', ['completed', 'rejected'])
            ->whereNull('lease_token')->where('updated_at', '<=', $cutoff);
        $protected = $db->query('ai_owner_routes')->select('proposal_id')->where('dedupe_until', '>', $stamp);
        foreach (['ai_run_steps', 'ai_tool_calls'] as $table) {
            $candidates->whereNotIn('run_id', $db->query($table)->select('run_id')->whereIn('proposal_id', $protected));
        }
        $locked = (clone $candidates)->orderBy('updated_at')->orderBy('run_id')->limit($limit)->lockForUpdate()->pluck('run_id');
        $ids = $candidates->whereIn('run_id', $locked)->pluck('run_id');
        $this->info("Expired terminal runs: {$ids->count()}");
        if ($ids->isEmpty()) {
            return 0;
        }

        // A proposal can also belong to a newer run. Keep its route until the last reference expires.
        $routes = $db->query('ai_owner_routes')->where('dedupe_until', '<=', $stamp)
            ->where(static function (Builder $query) use ($db, $ids): void {
                foreach (['ai_run_steps', 'ai_tool_calls'] as $table) {
                    $query->orWhereIn('proposal_id', $db->query($table)->select('proposal_id')->whereIn('run_id', $ids));
                }
            });
        // Lock runs, then proposal parents (step writers and tool-call FKs), then routes.
        // SQLite serializes writes. Recheck both references in each DELETE after any wait.
        $parents = $db->query('ai_proposals')->whereIn('proposal_id', (clone $routes)->select('proposal_id'))
            ->orderBy('proposal_id')->lockForUpdate()->pluck('proposal_id');
        $routes->whereIn('proposal_id', $parents);
        $proposals = (clone $routes)->orderBy('proposal_id')->lockForUpdate()->pluck('proposal_id');
        $routes->whereIn('proposal_id', $proposals);
        $dispatches = $db->query('ai_dispatches')->whereIn('proposal_id', $proposals)->whereIn('state', ['delivered', 'exhausted']);
        foreach (['ai_run_steps', 'ai_tool_calls'] as $table) {
            $live = $db->query($table)->select('proposal_id')->whereNotNull('proposal_id')->whereNotIn('run_id', $ids);
            $routes->whereNotIn('proposal_id', $live);
            $dispatches->whereNotIn('proposal_id', $live);
        }
        $calls = $db->query('ai_tool_calls')->whereIn('run_id', $ids);
        $steps = $db->query('ai_run_steps')->whereIn('run_id', $ids);
        if ($this->option('dry-run')) {
            $routeCount = $routes->count();
            $this->info("Settled dispatches: {$dispatches->count()}, tool calls: {$calls->count()}, run steps: {$steps->count()}");
        } else {
            $dispatches->delete();
            $routeCount = $routes->delete();
            $calls->delete();
            $steps->delete();
            $db->query('ai_run_inputs')->whereIn('run_id', $ids)->delete();
            $db->query('ai_chat_messages')->whereIn('run_id', $ids)->update(['run_id' => null]);
            $db->query('ai_runs')->whereIn('run_id', $ids)->delete();
        }

        $this->info("Expired owner routes: {$routeCount}");

        return $ids->count() + $routeCount;
    }
}

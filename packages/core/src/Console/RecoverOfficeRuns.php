<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Query\Builder;
use Override;
use Throwable;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Jobs\ResumeOfficeRun;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;

final class RecoverOfficeRuns extends Command
{
    #[Override]
    protected $signature = 'office:recover-runs {--limit=100 : Maximum rows per recovery pass}';

    #[Override]
    protected $description = 'Recover expired Office leases and retry due work';

    public function handle(OfficeDatabase $db, Clock $clock, Dispatcher $bus, ChatWorkspace $chat): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('The limit must be between 1 and 1000.');

            return self::INVALID;
        }
        $now = $db->clockNow($clock);
        $stamp = $db->utcTimestamp($now);
        $expired = ['lease_token' => null, 'lease_until' => null];
        $queueFailures = 0;
        $counts = $db->transaction(function () use ($db, $bus, $chat, $limit, $now, $stamp, $expired, &$queueFailures): array {
            // Reserve due work before clearing expired leases, so a row is queued only once.
            $due = $db->query('ai_runs')->where('worker_managed', true)
                ->where(fn (Builder $states): Builder => $states->whereIn('state', ['queued', 'reconcile'])
                    ->orWhere(fn (Builder $waiting): Builder => $waiting->where('channel', 'chat')->where('state', 'awaiting_approval')
                        ->whereExists($this->resolvedApproval($db, $stamp))))
                ->whereNull('lease_token')->where('cancel_requested', false)->where('next_attempt_at', '<=', $stamp);
            $reserved = $db->utcTimestamp($now->modify('+60 seconds'));
            $dueCount = 0;
            foreach ($this->candidates($db, $due, $limit, 'run_id', 'next_attempt_at')->get() as $row) {
                $id = QueryRecord::str($row, 'run_id');
                if ((clone $due)->where('run_id', $id)->update(['next_attempt_at' => $reserved]) === 1) {
                    $dueCount++;
                    $this->dispatch($db, $bus, new ResumeOfficeRun(
                        QueryRecord::str($row, 'tenant_id'), $id, $reserved, QueryRecord::str($row, 'updated_at'),
                    ), $queueFailures);
                }
            }

            $ready = $db->query('ai_dispatches')->where('state', 'ready')
                ->where('available_at', '<=', $db->utcTimestamp($now->modify('-60 seconds')));
            $readyCount = 0;
            foreach ($this->candidates($db, $ready, $limit, 'event_id', 'available_at')->get() as $row) {
                $attempts = QueryRecord::int($row, 'attempts');
                $delay = 60 * (1 << min($attempts, 6));
                $available = $db->utcTimestamp($now->modify("+{$delay} seconds"));
                $changed = (clone $ready)->where('event_id', QueryRecord::str($row, 'event_id'))
                    ->where('attempts', $attempts)->update(['available_at' => $available]);
                if ($changed === 1) {
                    $readyCount++;
                    $this->dispatch($db, $bus, new DispatchApprovedCommand(
                        QueryRecord::str($row, 'tenant_id'), QueryRecord::str($row, 'proposal_id'), $available,
                    ), $queueFailures);
                }
            }

            $runs = $db->query('ai_runs')->where('lease_until', '<=', $stamp);
            $calls = $db->query('ai_tool_calls')->where('lease_until', '<=', $stamp);
            $dispatches = $db->query('ai_dispatches')->where('lease_until', '<=', $stamp)->where('state', 'leased');
            $runCount = 0;
            foreach ($this->candidates($db, $runs, $limit, 'run_id')->get() as $row) {
                $runId = QueryRecord::str($row, 'run_id');
                $state = QueryRecord::str($row, 'state');
                $cancelled = QueryRecord::bool($row, 'cancel_requested');
                $nextState = $cancelled ? 'rejected' : ($state === 'running' ? 'reconcile' : $state);
                $changed = (clone $runs)->where('run_id', $runId)->where('lease_token', QueryRecord::str($row, 'lease_token'))
                    ->update($expired + ['state' => $nextState, 'updated_at' => $stamp]);
                $runCount += $changed;
                if ($changed === 1 && $cancelled && QueryRecord::str($row, 'channel') === 'chat') {
                    $sessionId = $db->query('ai_chat_messages')->where('run_id', $runId)->value('session_id');
                    if (is_string($sessionId) && $sessionId !== '') {
                        $chatContext = new CallContext(
                            tenantId: QueryRecord::str($row, 'tenant_id'),
                            projectScope: QueryRecord::str($row, 'project_scope'),
                            effectiveSubject: QueryRecord::str($row, 'effective_subject'),
                            policyRevision: QueryRecord::str($row, 'profile_revision'),
                        );
                        $chat->appendOnceForRun($chatContext, $sessionId, $runId, 'run.finished', [
                            'state' => 'cancelled',
                            'error' => null,
                        ], []);
                    }
                }
                if ($changed === 1 && QueryRecord::bool($row, 'worker_managed') && ! $cancelled && ! in_array($state, ['completed', 'rejected'], true)) {
                    $restore = $db->query('ai_runs')->where('run_id', $runId)
                        ->where('state', $nextState)->where('updated_at', $stamp)->whereNull('lease_token');
                    $this->dispatch($db, $bus, new ResumeOfficeRun(QueryRecord::str($row, 'tenant_id'), $runId),
                        $queueFailures, $restore, $row, $state);
                }
            }
            $callCount = 0;
            foreach ($this->candidates($db, $calls, $limit, 'run_id')->orderBy('call_id')->get() as $row) {
                $callCount += (clone $calls)->where([
                    'run_id' => QueryRecord::str($row, 'run_id'),
                    'call_id' => QueryRecord::str($row, 'call_id'),
                    'lease_token' => QueryRecord::str($row, 'lease_token'),
                ])->update($expired + ['updated_at' => $stamp]);
            }
            $dispatchCount = 0;
            foreach ($this->candidates($db, $dispatches, $limit, 'event_id')->get() as $row) {
                $proposal = QueryRecord::str($row, 'proposal_id');
                $changed = (clone $dispatches)->where('event_id', QueryRecord::str($row, 'event_id'))
                    ->where('lease_token', QueryRecord::str($row, 'lease_token'))
                    ->update($expired + ['state' => 'ready', 'available_at' => $stamp]);
                $dispatchCount += $changed;
                $tenant = $db->query('ai_owner_routes')->where('proposal_id', $proposal)->value('tenant_id');
                if ($changed === 1 && is_string($tenant)) {
                    $restore = $db->query('ai_dispatches')->where('proposal_id', $proposal)->where('state', 'ready')
                        ->where('available_at', $stamp)->where('attempts', QueryRecord::int($row, 'attempts'))->whereNull('lease_token');
                    $this->dispatch($db, $bus, new DispatchApprovedCommand($tenant, $proposal), $queueFailures, $restore, $row, 'leased');
                }
            }

            return [$runCount, $callCount, $dispatchCount, $dueCount, $readyCount];
        });
        $this->info(sprintf('Recovered %d run, %d tool and %d dispatch leases. Retried %d runs and %d ready dispatches.', ...$counts));
        if ($queueFailures > 0) {
            $this->error("Could not queue {$queueFailures} recoveries. They remain eligible for later recovery.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Recover missed decisions and expired proposals without waking open approvals. */
    private function resolvedApproval(OfficeDatabase $db, string $stamp): Builder
    {
        $calls = $db->table('ai_tool_calls');

        return $db->query('ai_tool_calls')
            ->join($db->table('ai_proposals').' as p', 'p.proposal_id', '=', $calls.'.proposal_id')
            ->leftJoin($db->table('ai_dispatches').' as d', 'd.proposal_id', '=', 'p.proposal_id')
            ->whereColumn($calls.'.run_id', $db->table('ai_runs').'.run_id')
            ->where($calls.'.state', 'awaiting_approval')
            ->where(fn (Builder $outcome): Builder => $outcome->where('p.decision', 'rejected')
                ->orWhereIn('d.state', ['delivered', 'exhausted'])
                ->orWhere(fn (Builder $expired): Builder => $expired->where('p.decision', 'pending')->where('p.expires_at', '<=', $stamp)));
    }

    private function dispatch(
        OfficeDatabase $db, Dispatcher $bus, ResumeOfficeRun|DispatchApprovedCommand $job,
        int &$failures, ?Builder $restore = null, ?object $row = null, ?string $state = null,
    ): void {
        $db->afterCommit(static function () use ($bus, $job, $restore, $row, $state, &$failures): void {
            try {
                $bus->dispatch($job);
            } catch (Throwable) {
                $failures++;
                if ($restore === null || $row === null) {
                    return;
                }
                // A concurrent claimant may have taken the work since the transaction committed.
                $restore->update([
                    'state' => $state,
                    'lease_token' => QueryRecord::str($row, 'lease_token'),
                    'lease_until' => QueryRecord::str($row, 'lease_until'),
                ]);
            }
        });
    }

    private function candidates(OfficeDatabase $db, Builder $query, int $limit, string $id, string $order = 'lease_until'): Builder
    {
        $candidates = (clone $query)->orderBy($order)->orderBy($id)->limit($limit);

        return $db->driver() === 'pgsql' ? $candidates->lock('for update skip locked') : $candidates;
    }
}

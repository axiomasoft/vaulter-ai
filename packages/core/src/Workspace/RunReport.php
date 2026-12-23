<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use Illuminate\Support\Str;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\RunReportAccess;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\RunStateReducer;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Ai\Core\Persistence\RunControls;

/** Read-only host API. Neither the run input nor any step payload is decrypted. */
final readonly class RunReport
{
    public function __construct(
        private OfficeDatabase $db,
        private ResourceDirectory $resources,
        private OwnerRoutes $routes,
        private RunControls $controls,
        private Clock $clock,
        private ?RunReportAccess $access = null,
    ) {}

    /** @return array<string, mixed> */
    public function show(CallContext $viewer, string $runId): array
    {
        if (! Str::isUuid($runId) || strtolower($runId) !== $runId) {
            throw OfficeException::resourceUnavailable();
        }

        return $this->db->transaction(function () use ($viewer, $runId): array {
            $run = $this->db->query('ai_runs')->where('tenant_id', $viewer->tenantId)
                ->where('project_scope', $viewer->projectScope)->where('run_id', $runId)->first()
                ?? throw OfficeException::resourceUnavailable();
            $initiator = QueryRecord::str($run, 'effective_subject');
            if ($initiator !== $viewer->effectiveSubject && $this->access?->canView($viewer, $runId, $initiator) !== true) {
                throw OfficeException::resourceUnavailable();
            }

            $controls = $this->controls->decode($run);
            $state = QueryRecord::bool($run, 'cancel_requested') && QueryRecord::str($run, 'state') === 'rejected'
                ? 'cancelled' : QueryRecord::str($run, 'state');
            $now = $this->db->clockNow($this->clock);
            $updated = $this->db->parseUtcTimestamp(QueryRecord::raw($run, 'updated_at')) ?? $now;
            $steps = $this->db->query('ai_run_steps')->where('run_id', $runId)->orderBy('step_id')
                ->get(['step_id', 'state', 'operation', 'resource_id', 'proposal_id', 'command_id', 'receipt_id', 'updated_at', 'verified_at_commit']);
            $ids = $proposals = $statuses = $proofs = [];
            $chatProposals = [];
            if (QueryRecord::str($run, 'channel') === 'chat') {
                $chatProposals = $this->db->query('ai_tool_calls')->where('run_id', $runId)
                    ->whereNotNull('proposal_id')->pluck('proposal_id', 'step_id')->all();
            }
            $waitingSince = null;
            foreach ($steps as $step) {
                $status = QueryRecord::str($step, 'state');
                $statuses[$status] = ($statuses[$status] ?? 0) + 1;
                if ($status === 'waiting') {
                    $since = $this->db->parseUtcTimestamp(QueryRecord::raw($step, 'updated_at')) ?? $updated;
                    $waitingSince = $waitingSince === null ? $since : min($since, $waitingSince);
                }
                $id = QueryRecord::nullableString($step, 'resource_id');
                $proposal = QueryRecord::nullableString($step, 'proposal_id') ?? $chatProposals[QueryRecord::int($step, 'step_id')] ?? null;
                $receipt = QueryRecord::nullableString($step, 'receipt_id');
                if ($id !== null && $receipt !== null && QueryRecord::bool($step, 'verified_at_commit')) {
                    $proofs[$id][$receipt] = true;
                }
                if ($id !== null && is_string($proposal)) {
                    $ids[$id] = $id;
                    $proposals[$proposal] = $proposal;
                }
            }

            $visible = $ids === [] ? [] : $this->resources->filterAccessible($viewer, array_values($ids), 'view');
            $routes = $this->routes->forProposalsInTransaction($viewer, array_values($proposals), $initiator);
            $results = [];
            $accepted = false;
            foreach ($steps as $step) {
                if (! in_array(QueryRecord::str($step, 'operation'), [OfficeOperation::Commit->value, OfficeOperation::Prepare->value], true)) {
                    continue;
                }
                $proposal = QueryRecord::nullableString($step, 'proposal_id') ?? $chatProposals[QueryRecord::int($step, 'step_id')] ?? null;
                if (! is_string($proposal)) {
                    continue;
                }
                $route = $routes[$proposal] ?? null;
                $id = QueryRecord::str($step, 'resource_id');
                $command = QueryRecord::nullableString($step, 'command_id');
                $receipt = QueryRecord::nullableString($step, 'receipt_id');
                if ($route?->receiptId === null || $route->resourceId !== $id
                    || ($command !== null && $route->commandId !== $command)
                    || ($receipt !== null && $route->receiptId !== $receipt)) {
                    continue;
                }
                $accepted = true;
                if (! isset($visible[$id])) {
                    continue;
                }
                $results[$proposal] = [
                    'step_id' => QueryRecord::int($step, 'step_id'),
                    'resource_id' => $id,
                    'proposal_id' => $proposal,
                    'command_id' => $route->commandId,
                    'receipt_id' => $route->receiptId,
                    'owner_status' => 'committed',
                    'verified_at_commit' => isset($proofs[$id][$route->receiptId]),
                ];
            }

            $reason = $controls['stopped'] ?? null;
            if ($reason === null && ! RunStateReducer::terminal($state) && $this->controls->remaining($run) === 0) {
                $reason = $this->controls->expiryReason($run);
            }
            $waiting = $reason === null && ! RunStateReducer::terminal($state)
                && in_array($state, ['queued', 'awaiting_approval', 'reconcile', 'partially_applied'], true);
            $outcome = $reason === null ? $state : ($accepted ? 'partially_applied' : 'rejected');
            $until = $this->db->parseUtcTimestamp(QueryRecord::raw($run, 'context_until'));

            $usage = $controls['usage'] ?? null;
            $hasCost = is_array($usage) && array_key_exists('cost', $usage) && $usage['cost'] !== null;
            $cost = $hasCost ? (float) $usage['cost'] : null;
            $unknownCost = ! $hasCost;
            $unconfirmedSteps = 0;
            foreach (['waiting', 'dispatched', 'pending', 'running'] as $unconfirmedState) {
                $unconfirmedSteps += $statuses[$unconfirmedState] ?? 0;
            }

            return [
                'run_id' => $runId,
                'initiator' => $initiator,
                'executor' => $controls['executor'] ?? QueryRecord::str($run, 'channel'),
                'channel' => QueryRecord::str($run, 'channel'),
                'state' => $state,
                'outcome' => $outcome,
                'step_count' => $steps->count(),
                'statuses' => $statuses,
                'unconfirmed_steps' => $unconfirmedSteps,
                'wait_seconds' => $waiting ? max(0, $now->getTimestamp() - ($waitingSince ?? $updated)->getTimestamp()) : 0,
                'limit_reason' => $reason,
                'limits' => $controls['limits'] ?? null,
                'used_steps' => $controls['steps'] ?? null,
                'used_reads' => $controls['reads'] ?? null,
                'usage' => is_array($usage) ? $usage : null,
                'cost' => $cost,
                'unknown_cost' => $unknownCost,
                'unknownCost' => $unknownCost,
                'next_action' => match (true) {
                    $reason !== null => 'new_run',
                    $state === 'awaiting_approval' => 'review',
                    in_array($state, ['reconcile', 'partially_applied'], true) => 'reconcile',
                    RunStateReducer::terminal($state) => 'none',
                    default => 'wait',
                },
                'context' => match (true) {
                    $until === null => 'legacy',
                    QueryRecord::raw($run, 'context_pruned_at') !== null => 'pruned',
                    $until <= $now => 'expired',
                    default => 'retained',
                },
                'results' => array_values($results),
            ];
        }, $viewer->tenantId);
    }
}

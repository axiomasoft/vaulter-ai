<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Actions;

use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy;
use Vaulter\Ai\Core\Contracts\ProposalSuggestionPort;
use Vaulter\Ai\Core\Contracts\ProposalTargetCompatibility;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\TransactionalProposalSuggestions;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Jobs\ExecuteChatRun;
use Vaulter\Ai\Core\Operations\Commit;
use Vaulter\Ai\Core\Persistence\DefaultProposalApprovalPolicy;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Workspace\ChannelChatBridge;

/** For the host's authenticated approval application. The two contexts are resolved by the host. */
final readonly class ResolveProposal
{
    private ProposalApprovalPolicy $approvalPolicy;

    public function __construct(
        private OfficeDatabase $db,
        private Proposals $proposals,
        private OwnerRoutes $routes,
        private ResourceDirectory $directory,
        private Commit $commit,
        private Dispatcher $bus,
        private Clock $clock,
        ?ProposalApprovalPolicy $approvalPolicy = null,
        private ?Runs $runs = null,
        private ?ChannelChatBridge $channelBridge = null,
        private ?ProposalSuggestionPort $suggestions = null,
        private ?Container $container = null,
        private ?HostPolicy $hostPolicy = null,
        private ?ProposalTargetCompatibility $compatibility = null,
        private ?OfficeRegistry $registry = null,
    ) {
        $this->approvalPolicy = $approvalPolicy ?? new DefaultProposalApprovalPolicy($this->directory, $this->registry);
    }

    /** Returns false for an already decided proposal. A matching approval retry can republish its ready dispatch. */
    public function resolve(
        CommandScope $scope,
        string $proposalId,
        string $digest,
        CallContext $approver,
        bool $approved,
        bool $workspace = false,
        ?string $requestedCommandId = null,
        bool $strictReplay = false,
    ): bool {
        $initiator = $scope->context;
        if (($approver->attributes['office_subagent'] ?? null) === true
            || isset($approver->attributes['office_run_id']) || isset($approver->attributes['office_delegation_id'])
            || $approver->tenantId !== $initiator->tenantId || $approver->projectScope !== $initiator->projectScope
            || ($resource = $this->directory->findAccessible($approver, $scope->resourceId, 'view')) === null) {
            throw OfficeException::resourceUnavailable();
        }

        // Compare the authorized plan before locking. A concurrent decision takes precedence
        // over any failure, including a conflict detected while reading the workbook.
        $candidate = $approved ? $this->proposals->find($initiator, $scope->resourceId, $proposalId) : null;
        $checked = null;
        $failure = null;
        if ($candidate?->decision === 'pending' && $candidate->hasPayload
            && $candidate->plan->approval === ApprovalMode::Human && hash_equals($candidate->plan->digest, $digest)
            && $this->needsComparison($candidate->plan, $workspace)
            && $this->approvalPolicy->canApprove($approver, $resource, $candidate)) {
            $checked = $candidate->plan;
            $failure = $this->comparisonFailure($scope, $candidate);
        }

        return $this->db->transaction(function () use ($scope, $proposalId, $digest, $approver, $approved, $initiator, $workspace, $requestedCommandId, $strictReplay, $checked, $failure): bool {
            // Re-read the decision and both parties' permissions after acquiring the lock.
            $proposal = $this->proposals->findInTransaction($initiator, $scope->resourceId, $proposalId, lock: true);
            $reviewerResource = $this->directory->findAccessible($approver, $scope->resourceId, 'view');
            if ($proposal === null || (! $proposal->hasPayload && (! $strictReplay || $proposal->decision === 'pending')) || $reviewerResource === null
                || ! $this->approvalPolicy->canApprove($approver, $reviewerResource, $proposal)) {
                throw OfficeException::resourceUnavailable();
            }
            $plan = $proposal->plan;
            if ($plan->approval !== ApprovalMode::Human || ! hash_equals($plan->digest, $digest)) {
                throw OfficeException::preconditionFailed();
            }

            $route = $workspace ? $this->routes->forProposal($initiator, $proposalId) : null;
            $assigned = $route->commandId ?? $proposal->decisionCommandId
                ?? ($workspace ? $this->runs?->findLatestStepForProposalInScope($approver, $proposalId, OfficeOperation::Commit)?->commandId : null);
            if ($strictReplay && (
                ($proposal->decision !== 'pending' && $proposal->decision !== ($approved ? 'approved' : 'rejected'))
                || ($requestedCommandId !== null && $requestedCommandId !== $assigned
                    && ($assigned !== null || $proposal->decision !== 'pending'))
            )) {
                throw new OfficeException(ErrorCode::IdempotencyConflict);
            }

            if ($workspace) {
                $scope = new CommandScope($initiator, $scope->resourceId, $assigned ?? $scope->commandId);
            }
            if ($proposal->decision !== 'pending') {
                if ($approved && $proposal->decision === 'approved'
                    && $this->db->query('ai_dispatches')->where('proposal_id', $proposalId)->where('state', 'ready')->exists()
                    && $this->routes->find($scope)?->proposalId === $proposalId) {
                    // A previous approval may have committed before its job reached the queue.
                    $this->publishAfterCommit($initiator->tenantId, $proposalId);
                }

                return false;
            }

            if ($this->container?->bound(ApprovedCommandContextResolver::class) === true) {
                $initiator = $this->container->make(ApprovedCommandContextResolver::class)->resolve($initiator->tenantId, $proposalId);
            } elseif ($this->hostPolicy?->profile($initiator)->requireHostRevision === true) {
                $initiator = null;
            }
            if ($initiator === null || $initiator->tenantId !== $proposal->tenantId
                || $initiator->projectScope !== $proposal->projectScope
                || $initiator->effectiveSubject !== $proposal->effectiveSubject) {
                throw OfficeException::resourceUnavailable();
            }
            $scope = new CommandScope($initiator, $scope->resourceId, $scope->commandId, $scope->requestFingerprint);
            if (! $approved) {
                $this->commit->authorizeRejection($scope, $proposal);
            } elseif ($checked !== null || $this->needsComparison($plan, $workspace)) {
                if ($checked === null || ! $checked->base->equals($plan->base) || $checked->command !== $plan->command
                    || $checked->ownerKey !== $plan->ownerKey || $checked->targets !== $plan->targets
                    || $checked->preconditions !== $plan->preconditions) {
                    throw OfficeException::preconditionFailed();
                }
                $this->commit->recheckApproval($scope, $proposal);
            } else {
                $this->commit->authorize($scope, $proposal);
            }

            // The comparison or the lock wait can take us past expiry.
            $now = $this->db->clockNow($this->clock);
            if (new DateTimeImmutable($plan->expiresAt) <= $now) {
                throw new OfficeException(ErrorCode::ProposalExpired);
            }

            if ($failure !== null) {
                throw $failure;
            }

            if (! $this->proposals->decide($initiator, $scope->resourceId, $proposalId, $approver->effectiveSubject, $approved, $now, $scope->commandId)) {
                throw new OfficeException(ErrorCode::ProposalExpired);
            }
            $decided = $this->suggestions instanceof TransactionalProposalSuggestions
                ? $this->proposals->findInTransaction($initiator, $scope->resourceId, $proposalId)
                : $proposal;
            $this->suggestions?->onProposalDecided($approver, $decided ?? $proposal, $approved ? 'approved' : 'rejected');
            if ($approved) {
                $this->routes->bindInTransaction($scope, $plan);
                $this->db->query('ai_dispatches')->insert([
                    'event_id' => $this->db->newUuid(),
                    'tenant_id' => $initiator->tenantId,
                    'proposal_id' => $proposalId,
                    'available_at' => $this->db->utcTimestamp($now),
                ]);
                $this->publishAfterCommit($initiator->tenantId, $proposalId);
            } else {
                if ($this->runs !== null) {
                    $this->runs->syncProposalOutcomeInTransaction(
                        context: $initiator,
                        proposalId: $proposalId,
                        stepState: 'failed',
                        safeError: 'proposal_rejected',
                    );
                }
                $this->publishRejectedChatResumes($initiator, $proposalId);
            }

            return true;
        }, $initiator->tenantId);
    }

    private function needsComparison(PreparedPlan $plan, bool $workspace): bool
    {
        $citation = $plan->preconditions['citation'] ?? null;

        return (is_array($citation) && isset($citation['comparison']))
            || ($this->compatibility !== null && ($workspace || in_array($plan->command, ['sheet.fill_formula@1', 'sheet.fill_formula@2'], true)));
    }

    private function comparisonFailure(CommandScope $scope, StoredProposal $proposal): ?OfficeException
    {
        try {
            $this->commit->authorize($scope, $proposal);
            if (new DateTimeImmutable($proposal->plan->expiresAt) <= $this->db->clockNow($this->clock)) {
                return new OfficeException(ErrorCode::ProposalExpired);
            }
            $reason = $this->compatibility?->incompatibility($scope->context, $proposal);

            return $reason === null ? null : new OfficeException($reason);
        } catch (OfficeException $failure) {
            return $failure;
        }
    }

    private function publishAfterCommit(string $tenantId, string $proposalId): void
    {
        $this->db->afterCommit(function () use ($tenantId, $proposalId): void {
            $this->bus->dispatch(new DispatchApprovedCommand($tenantId, $proposalId));
        });
    }

    private function publishRejectedChatResumes(CallContext $initiator, string $proposalId): void
    {
        $chatRunIds = $this->findLinkedChatRunIds($initiator, $proposalId);
        $externalLinks = $this->channelBridge !== null ? $this->findLinkedExternalChatSessions($initiator, $proposalId) : [];
        if ($chatRunIds === [] && $externalLinks === []) {
            return;
        }

        $this->db->afterCommit(function () use ($initiator, $chatRunIds, $externalLinks): void {
            foreach ($chatRunIds as $chatRunId) {
                new ExecuteChatRun($initiator->tenantId, $chatRunId)->dispatchTo($this->bus);
            }
            foreach ($externalLinks as $link) {
                $this->channelBridge?->syncExternalRunEvents($initiator, $link['session_id'], $link['run_id'], $link['scope']);
            }
        });
    }

    /** @return list<array{session_id:string, run_id:string, scope:list<string>}> */
    private function findLinkedExternalChatSessions(CallContext $initiator, string $proposalId): array
    {
        $stepsTable = $this->db->table('ai_run_steps');
        $runsTable = $this->db->table('ai_runs');
        $msgsTable = $this->db->table('ai_chat_messages');
        $rows = $this->db->connection()->table($stepsTable)
            ->join($runsTable, $runsTable.'.run_id', '=', $stepsTable.'.run_id')
            ->join($msgsTable, $msgsTable.'.run_id', '=', $runsTable.'.run_id')
            ->where($msgsTable.'.role', 'user')
            ->where($stepsTable.'.proposal_id', $proposalId)
            ->where($runsTable.'.tenant_id', $initiator->tenantId)
            ->where($runsTable.'.project_scope', $initiator->projectScope)
            ->where($runsTable.'.effective_subject', $initiator->effectiveSubject)
            ->where($runsTable.'.channel', '!=', 'chat')
            ->distinct()
            ->get([$msgsTable.'.session_id', $runsTable.'.run_id', $msgsTable.'.resource_scope_json']);

        $links = [];
        foreach ($rows as $row) {
            $sessionId = QueryRecord::str($row, 'session_id');
            $runId = QueryRecord::str($row, 'run_id');
            $rawScope = json_decode(QueryRecord::str($row, 'resource_scope_json'), true);
            if ($sessionId !== '' && $runId !== '' && is_array($rawScope)) {
                /** @var list<string> $scope */
                $scope = array_values(array_filter($rawScope, is_string(...)));
                $links[] = ['session_id' => $sessionId, 'run_id' => $runId, 'scope' => $scope];
            }
        }

        return $links;
    }

    /** @return list<string> */
    private function findLinkedChatRunIds(CallContext $initiator, string $proposalId): array
    {
        $callsTable = $this->db->table('ai_tool_calls');
        $runsTable = $this->db->table('ai_runs');
        $rows = $this->db->connection()->table($callsTable)
            ->join($runsTable, $runsTable.'.run_id', '=', $callsTable.'.run_id')
            ->where($callsTable.'.proposal_id', $proposalId)
            ->where($runsTable.'.tenant_id', $initiator->tenantId)
            ->where($runsTable.'.project_scope', $initiator->projectScope)
            ->where($runsTable.'.channel', 'chat')
            ->whereNotIn($runsTable.'.state', ['completed', 'rejected'])
            ->distinct()
            ->get([$callsTable.'.run_id']);

        $ids = [];
        foreach ($rows as $row) {
            $rid = QueryRecord::str($row, 'run_id');
            if ($rid !== '') {
                $ids[] = $rid;
            }
        }

        return $ids;
    }
}

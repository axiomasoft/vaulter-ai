<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Operations;

use DateTimeImmutable;
use LogicException;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\ConditionalGuardedCommandOwner;
use Vaulter\Ai\Core\Contracts\GuardedCommandOwner;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy;
use Vaulter\Ai\Core\Contracts\ProposalCommitGuard;
use Vaulter\Ai\Core\Contracts\ProposalSuggestionPort;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\TransactionalProposalSuggestions;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Data\OwnerRoute;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Protocol\RequestFingerprint;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

final readonly class Commit
{
    public function __construct(
        private ResourceDirectory $directory,
        private HostPolicy $policy,
        private OfficeRegistry $registry,
        private Proposals $proposals,
        private OwnerRoutes $routes,
        private Clock $clock,
        private OfficeDatabase $db,
        private ?ProposalApprovalPolicy $approvalPolicy = null,
        private ?ProposalSuggestionPort $suggestions = null,
        private ?ProposalCommitGuard $commitGuard = null,
        private ?RunAuthority $authority = null,
    ) {}

    public function handle(CallContext $context, OfficeRequest $request): OfficeResponse
    {
        $input = $request->input;
        $resourceId = $input->resource_id ?? null;
        $commandId = $input->command_id ?? null;
        $proposalId = $input->proposal_id ?? null;
        $digest = $input->digest ?? null;
        if (! is_string($resourceId) || ! is_string($commandId) || ! is_string($proposalId) || ! is_string($digest)) {
            throw OfficeException::invalidInput();
        }

        $scope = new CommandScope($context, $resourceId, $commandId);
        $route = $this->routes->find($scope);
        $proposal = $this->proposals->find($context, $resourceId, $route->proposalId ?? $proposalId);
        if ($proposal === null || ($route === null && ! $proposal->hasPayload)) {
            throw OfficeException::resourceUnavailable();
        }
        $plan = $proposal->plan;
        $outcome = null;
        if ($route === null) {
            $this->authorize($scope, $proposal);
            $existingRoute = $this->routes->forProposal($context, $plan->proposalId);
            if ($existingRoute !== null && $existingRoute->commandId !== $commandId) {
                throw new OfficeException(ErrorCode::IdempotencyConflict);
            }
            if (! hash_equals($plan->digest, $digest)) {
                throw OfficeException::preconditionFailed();
            }
            if ($proposal->decision !== 'approved') {
                throw new OfficeException($proposal->decision === 'pending' ? ErrorCode::ApprovalRequired : ErrorCode::PreconditionFailed);
            }
            if (new DateTimeImmutable($plan->expiresAt) <= $this->clock->now()) {
                throw new OfficeException(ErrorCode::ProposalExpired);
            }
            if ($this->registry->owner($plan->ownerKey) === null) {
                throw OfficeException::temporarilyUnavailable();
            }
            $route = $this->routes->bind($scope, $plan);
        } else {
            $this->editableResource($scope, $proposal);
            $outcome = $this->recordedOutcome($scope, $proposal, $route, $proposalId, $digest);
        }

        $outcome = $this->execute($scope, $proposal, $route, $proposalId, $digest, $outcome);
        if ($outcome->state === 'rejected') {
            throw new OfficeException($outcome->reason ?? throw new LogicException('The owner omitted the rejection reason.'));
        }
        if ($outcome->receiptId !== null && $outcome->receiptId !== $route->receiptId) {
            $this->routes->settle($scope, $outcome->receiptId);
        }

        return CommandResult::response(OfficeOperation::Commit, $outcome);
    }

    public function authorize(CommandScope $scope, StoredProposal $proposal): void
    {
        $this->authorizePending($scope, $proposal, $this->editableResource($scope, $proposal), requireCurrent: true);
    }

    /** Recheck permissions and live markers under lock after comparing pinned revisions. */
    public function recheckApproval(CommandScope $scope, StoredProposal $proposal): void
    {
        $this->authorizePending($scope, $proposal, $this->editableResource($scope, $proposal), requireCurrent: true, compareRevisions: false);
    }

    /** A reviewer can dismiss stale evidence while they can still see the source. */
    public function authorizeRejection(CommandScope $scope, StoredProposal $proposal): void
    {
        $this->authorizePending($scope, $proposal, $this->editableResource($scope, $proposal), requireCurrent: false);
    }

    private function editableResource(CommandScope $scope, StoredProposal $proposal): ResourceEntry
    {
        $permission = $this->registry->command($proposal->plan->command)?->descriptor()->requiredPermission ?? 'edit';
        if ($permission === '') {
            $permission = 'edit';
        }
        $entry = $this->directory->findAccessible($scope->context, $scope->resourceId, $permission);
        if ($entry === null || ! $this->policy->allowsCommand($scope->context, $entry, $proposal->plan->command)) {
            throw OfficeException::resourceUnavailable();
        }

        return $entry;
    }

    private function authorizePending(CommandScope $scope, StoredProposal $proposal, ResourceEntry $entry, bool $requireCurrent, bool $compareRevisions = true): void
    {
        if (isset($proposal->plan->preconditions[RunAuthority::BINDING]) && $this->authority === null) {
            throw OfficeException::resourceUnavailable();
        }
        if ($requireCurrent) {
            $this->authority?->assertPlan($scope->context, $proposal->plan);
        } else {
            $this->authority?->assertRejection($scope->context, $proposal->plan);
        }
        $citation = $proposal->plan->preconditions['citation'] ?? null;
        if (is_array($citation) && (! is_string($citation['resource_id'] ?? null)
            || $this->directory->findAccessible($scope->context, $citation['resource_id']) === null)) {
            throw OfficeException::resourceUnavailable();
        }
        if ($requireCurrent && is_array($citation) && isset($citation['revision_marker'])
            && $this->authority?->citationCurrent($scope->context, $citation, $compareRevisions) !== true) {
            throw OfficeException::scopeChanged();
        }
        // A later lock must still allow replay of an already recorded receipt.
        if ($entry->isReadOnly()) {
            throw OfficeException::unsupportedContent();
        }
        $profile = $this->policy->profile($scope->context);
        if (! $profile->acceptsHostRevision($proposal->hostPolicyRevision, $scope->context)) {
            throw OfficeException::scopeChanged();
        }
        if ($profile->revision !== $proposal->policyRevision || $profile->approval !== $proposal->plan->approval) {
            throw OfficeException::preconditionFailed();
        }
        if ($proposal->plan->approval === ApprovalMode::Human
            && $proposal->decision === 'approved'
            && $this->approvalPolicy !== null
            && ! $this->approvalPolicy->isApprovalStillValidForCommit($scope->context, $entry, $proposal)) {
            throw OfficeException::resourceUnavailable();
        }
    }

    public function authorizeRoute(
        CommandScope $scope,
        StoredProposal $proposal,
        OwnerRoute $route,
        string $proposalId,
        string $digest,
        bool $allowViewRecovery = false,
    ): ?CommandOutcome {
        $entry = $allowViewRecovery ? null : $this->editableResource($scope, $proposal);
        // Host recovery can reconcile an already accepted command with view access after a role change.
        $outcome = $this->recordedOutcome($scope, $proposal, $route, $proposalId, $digest);
        if ($outcome === null) {
            if ($entry === null) {
                $this->authorize($scope, $proposal);
            } else {
                $this->authorizePending($scope, $proposal, $entry, requireCurrent: true);
            }
        }

        return $outcome;
    }

    /** Read the existing owner outcome, including when a worker can still view the resource. */
    public function recordedOutcome(CommandScope $scope, StoredProposal $proposal, OwnerRoute $route, string $proposalId, string $digest): ?CommandOutcome
    {
        if ($this->directory->findAccessible($scope->context, $scope->resourceId, 'view') === null) {
            throw OfficeException::resourceUnavailable();
        }
        $this->assertRoute($scope, $proposal, $route, $proposalId, $digest);
        $owner = $this->registry->owner($route->ownerKey) ?? throw OfficeException::temporarilyUnavailable();
        try {
            $outcome = $owner->status(new CommandScope($scope->context, $scope->resourceId, $scope->commandId, $route->fingerprint));
        } catch (OfficeException $failure) {
            if ($failure->errorCode === ErrorCode::OperationUnknown && $route->receiptId === null) {
                return null;
            }

            throw $failure;
        }
        if ($outcome->commandId !== $scope->commandId
            || ($outcome->state === 'committed' && ($outcome->receiptId === null || $outcome->receiptId === '' || $outcome->marker === null))
            || ($route->receiptId !== null && ($outcome->state !== 'committed' || $route->receiptId !== $outcome->receiptId))) {
            throw OfficeException::temporarilyUnavailable();
        }

        return in_array($outcome->state, ['committed', 'rejected'], true) ? $outcome : null;
    }

    private function assertRoute(CommandScope $scope, StoredProposal $proposal, OwnerRoute $route, string $proposalId, string $digest): void
    {
        if ($route->resourceId !== $scope->resourceId || $route->commandId !== $scope->commandId
            || $route->proposalId !== $proposalId || $proposal->plan->proposalId !== $proposalId
            || ! hash_equals($route->fingerprint, RequestFingerprint::of($proposal->plan->command, $proposalId, $digest))) {
            throw new OfficeException(ErrorCode::IdempotencyConflict);
        }
        if ($route->dedupeUntil <= $this->clock->now()) {
            throw new OfficeException(ErrorCode::IdempotencyWindowExpired);
        }
        if ($proposal->decision !== 'approved' || ! hash_equals($proposal->plan->digest, $digest)) {
            throw OfficeException::preconditionFailed();
        }
    }

    public function execute(
        CommandScope $scope,
        StoredProposal $proposal,
        OwnerRoute $route,
        string $proposalId,
        string $digest,
        ?CommandOutcome $recorded = null,
        ?string $dispatchLease = null,
    ): CommandOutcome {
        $outcome = $recorded;
        if ($outcome === null) {
            $this->assertRoute($scope, $proposal, $route, $proposalId, $digest);
            $this->authorize($scope, $proposal);
            if (new DateTimeImmutable($proposal->plan->expiresAt) <= $this->clock->now()) {
                throw new OfficeException(ErrorCode::ProposalExpired);
            }
            $owner = $this->registry->owner($route->ownerKey) ?? throw OfficeException::temporarilyUnavailable();
            $assertCanCommit = function () use ($scope, $route, $proposalId, $digest, $dispatchLease): void {
                $proposal = $this->proposals->findInTransaction($scope->context, $scope->resourceId, $proposalId, lock: true)
                    ?? throw OfficeException::resourceUnavailable();
                $this->assertRoute($scope, $proposal, $route, $proposalId, $digest);
                $dispatch = $this->db->query('ai_dispatches')->where('proposal_id', $proposalId)->lockForUpdate()
                    ->first(['state', 'lease_token', 'lease_until']);
                if (($dispatch->state ?? null) === 'exhausted' || $this->commitGuard?->blocksCommit($proposal) === true) {
                    throw OfficeException::preconditionFailed();
                }
                if ($dispatchLease !== null && ($dispatch === null || $dispatch->state !== 'leased' || $dispatch->lease_token !== $dispatchLease
                    || $this->db->parseUtcTimestamp($dispatch->lease_until) <= $this->clock->now())) {
                    throw OfficeException::temporarilyUnavailable();
                }
                if (isset($proposal->plan->preconditions[RunAuthority::BINDING]) || isset($proposal->plan->preconditions['citation'])) {
                    $this->authorize($scope, $proposal);
                }
                if (! $proposal->hasPayload) {
                    throw OfficeException::resourceUnavailable();
                }
            };
            // Legacy host executors still need a separate tenant transaction for the guard.
            if ($owner instanceof GuardedCommandOwner && (! $owner instanceof ConditionalGuardedCommandOwner || $owner->supportsGuardedCommit())) {
                $outcome = $owner->commitGuarded($scope, $proposal->plan, $assertCanCommit);
            } else {
                $this->db->transaction($assertCanCommit, $scope->context->tenantId);
                $outcome = $owner->commit($scope, $proposal->plan);
            }
        }
        if ($outcome->commandId !== $scope->commandId) {
            throw OfficeException::temporarilyUnavailable();
        }
        if (! $this->suggestions instanceof TransactionalProposalSuggestions
            || in_array($outcome->state, ['committed', 'rejected'], true)) {
            $this->suggestions?->onProposalCommitted($scope, $proposal, $outcome);
        }

        return $outcome;
    }
}

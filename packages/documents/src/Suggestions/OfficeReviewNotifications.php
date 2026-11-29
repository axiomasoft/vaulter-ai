<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Suggestions;

use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\TransactionalProposalSuggestions;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Protocol\RequestFingerprint;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Contracts\OfficeSettlementReader;
use Vaulter\Ai\Documents\Data\TerminalSettlement;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;

/** Writes desired versions only. Review is called by the background reconciler. */
final readonly class OfficeReviewNotifications implements TransactionalProposalSuggestions
{
    public const string TABLE = 'ai_review_projections';

    public function __construct(
        private OfficeDatabase $db,
        private Clock $clock,
        private Container $container,
        private Repository $config,
        private OwnerRoutes $routes,
        private OfficeRegistry $registry,
    ) {}

    public function port(): ?ProposalMirrorPort
    {
        if ($this->config->get('vaulter-ai-documents.review_mirror.enabled') !== true
            || ! $this->container->bound(ProposalMirrorPort::class)) {
            return null;
        }
        $port = $this->container->make(ProposalMirrorPort::class);

        return $port->contractVersion() === 1 ? $port : null;
    }

    public function onProposalPrepared(CallContext $context, ResourceEntry $resource, PreparedPlan $plan): void
    {
        if ($this->eligible($plan) && $this->port() !== null) {
            $this->start(
                $plan, $context->tenantId, $context->projectScope, $context->effectiveSubject,
                'prepared', $this->db->clockNow($this->clock),
            );
        }
    }

    public function onProposalDecided(CallContext $context, StoredProposal $proposal, string $decision): void
    {
        if ($this->eligible($proposal->plan) && $proposal->decidedAt !== null) {
            $this->advance($proposal, $decision === 'approved' ? 'approved' : 'declined', $proposal->decidedAt, $proposal->decisionCommandId);
        }
    }

    public function onProposalCommitted(CommandScope $scope, StoredProposal $proposal, CommandOutcome $outcome): void
    {
        if (! $this->eligible($proposal->plan) || ! in_array($outcome->state, ['committed', 'rejected'], true)) {
            return;
        }

        $this->db->transaction(function () use ($proposal, $scope, $outcome): void {
            if (! $this->forProposal($proposal)->whereIn('phase', ['prepared', 'approved'])->exists()) {
                return;
            }
            $settlement = $this->settlement($proposal);
            if ($settlement !== null && $settlement->state === $outcome->state && $settlement->receiptId === $outcome->receiptId) {
                $this->recordSettlement($proposal, $settlement, $scope->commandId);
            }
        }, $scope->context->tenantId);
    }

    public function settlement(StoredProposal $proposal): ?TerminalSettlement
    {
        $bound = $this->routes->boundForProposal($proposal);
        $owner = $bound === null ? null : $this->registry->owner($bound->route->ownerKey);

        return $owner instanceof OfficeSettlementReader ? $owner->lookup($bound) : null;
    }

    public function recordSettlement(StoredProposal $proposal, TerminalSettlement $settlement, ?string $commandId): void
    {
        if ($settlement->receiptId !== null && ($bound = $this->routes->boundForProposal($proposal)) !== null) {
            $this->routes->settleBound($bound, $settlement->receiptId);
        }
        $phase = self::settlementPhase($settlement);
        $this->advance($proposal, $phase, $settlement->occurredAt, $commandId, $settlement->receiptId, $settlement->reason?->value);
    }

    public static function settlementPhase(TerminalSettlement $settlement): string
    {
        return $settlement->state === 'committed' ? 'committed' : match ($settlement->reason) {
            ErrorCode::ResourceUnavailable, ErrorCode::UnsupportedContent => 'unavailable',
            ErrorCode::ProposalExpired => 'expired',
            default => 'conflict',
        };
    }

    public function expire(StoredProposal $proposal, DateTimeImmutable $now): void
    {
        $this->advance($proposal, 'expired', $now, reason: ErrorCode::ProposalExpired->value);
    }

    public function supersede(StoredProposal $proposal, DateTimeImmutable $now, string $reason): void
    {
        $this->advance($proposal, 'superseded', $now, reason: $reason);
    }

    /** Null means the journal state could not be verified. */
    public function pendingOwnerCommand(StoredProposal $proposal, ?CallContext $initiator): ?bool
    {
        $bound = $this->routes->boundForProposal($proposal);
        if ($bound === null) {
            return false;
        }
        if ($bound->route->receiptId !== null) {
            return true;
        }
        if (($proposal->plan->preconditions['write_mode'] ?? null) !== 'journal') {
            return false;
        }
        $owner = $this->registry->owner($bound->route->ownerKey);
        if ($initiator === null || $owner === null) {
            return null;
        }

        try {
            $owner->status(new CommandScope($initiator, $bound->route->resourceId, $bound->route->commandId, $bound->route->fingerprint));

            // A command appeared after the settlement lookup. Let the next sweep reconcile it.
            return true;
        } catch (OfficeException $failure) {
            return $failure->errorCode === ErrorCode::OperationUnknown ? false : null;
        }
    }

    public function eligible(PreparedPlan $plan): bool
    {
        return $plan->command === ReplaceExact::COMMAND && $plan->approval === ApprovalMode::Human
            && ($plan->preconditions['type'] ?? null) === 'vaulter/rich-text';
    }

    public function forProposal(StoredProposal $proposal): Builder
    {
        return $this->db->query(self::TABLE)->where([
            'tenant_id' => $proposal->tenantId,
            'project_scope' => $proposal->projectScope,
            'resource_id' => $proposal->plan->resourceId,
            'proposal_id' => $proposal->plan->proposalId,
        ]);
    }

    public function backfill(StoredProposal $proposal, string $phase, DateTimeImmutable $at, ?string $receipt, ?string $reason): void
    {
        $commandId = $proposal->decisionCommandId;
        if ($commandId === null && $proposal->decision === 'approved') {
            $commandId = $this->routes->boundForProposal($proposal)?->route->commandId;
        }
        $this->start(
            $proposal->plan, (string) $proposal->tenantId, (string) $proposal->projectScope, (string) $proposal->effectiveSubject,
            $phase, $at, $commandId, $receipt, $reason, $proposal->approverSubject, $proposal->decidedAt,
        );
    }

    private function start(
        PreparedPlan $plan,
        string $tenant,
        string $project,
        string $initiator,
        string $phase,
        DateTimeImmutable $at,
        ?string $commandId = null,
        ?string $receiptId = null,
        ?string $reason = null,
        ?string $decidedBy = null,
        ?DateTimeImmutable $decidedAt = null,
    ): void {
        $stamp = $this->db->utcTimestamp($this->db->clockNow($this->clock));
        $this->db->query(self::TABLE)->insertOrIgnore([
            'id' => $this->db->newUuid(),
            'tenant_id' => $tenant,
            'project_scope' => $project,
            'resource_id' => $plan->resourceId,
            'proposal_id' => $plan->proposalId,
            'initiator_subject' => $initiator,
            'owner_key' => $plan->ownerKey,
            'fingerprint' => bin2hex(RequestFingerprint::of($plan->command, $plan->proposalId, $plan->digest)),
            'source_version' => 1,
            'phase' => $phase,
            'command_id' => $commandId,
            'receipt_id' => $receiptId,
            'reason' => $reason,
            'available_at' => $stamp,
            'reconcile_at' => match ($phase) {
                'prepared' => $this->db->utcTimestamp(new DateTimeImmutable($plan->expiresAt)),
                'approved' => $stamp,
                default => null,
            },
            'decided_by_subject' => $decidedBy,
            'decided_at' => $decidedAt === null ? null : $this->db->utcTimestamp($decidedAt),
            'occurred_at' => $this->db->utcTimestamp($at),
        ]);
    }

    private function advance(
        StoredProposal $proposal,
        string $phase,
        DateTimeImmutable $occurredAt,
        ?string $commandId = null,
        ?string $receiptId = null,
        ?string $reason = null,
    ): void {
        $query = $this->forProposal($proposal);
        $row = (clone $query)->lockForUpdate()->first();
        if ($row === null || ! in_array($row->phase, ['prepared', 'approved'], true) || $row->phase === $phase) {
            return;
        }
        $stamp = $this->db->utcTimestamp($this->db->clockNow($this->clock));
        $query->increment('source_version', 1, [
            'phase' => $phase,
            'command_id' => $commandId ?? $row->command_id,
            'receipt_id' => $receiptId,
            'reason' => $reason,
            'decided_by_subject' => $proposal->approverSubject,
            'decided_at' => $proposal->decidedAt === null ? null : $this->db->utcTimestamp($proposal->decidedAt),
            'occurred_at' => $this->db->utcTimestamp($occurredAt),
            'available_at' => $row->last_error === 'mirror_identity_mismatch' ? null : $stamp,
            'reconcile_at' => $phase === 'approved' ? $stamp : null,
            'attempts' => 0,
            'lease_token' => null,
            'lease_expires_at' => null,
            'last_error' => $row->last_error === 'mirror_identity_mismatch' ? $row->last_error : null,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Suggestions;

use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Protocol\RequestFingerprint;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Host\TextDocumentAccess;
use Vaulter\Ai\Documents\Writing\DriveDocumentMutation;
use Vaulter\Ai\Documents\Writing\TextProposalCompatibility;
use Vaulter\Documents\Exceptions\DocumentStatePendingException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Contracts\LegacyAttachResult;
use Vaulter\EditorPro\Review\Contracts\MirrorPhase;
use Vaulter\EditorPro\Review\Contracts\MirrorResult;
use Vaulter\EditorPro\Review\Contracts\MirrorTextTarget;
use Vaulter\EditorPro\Review\Contracts\OfficeMirrorState;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;
use Vaulter\Tenancy\RestoreTenantContext;

/**
 * @phpstan-type ProjectionRow stdClass&object{
 *     id: string, tenant_id: string, project_scope: string, resource_id: string, proposal_id: string,
 *     initiator_subject: string, owner_key: string, fingerprint: string, source_version: int|numeric-string,
 *     phase: string, command_id: ?string, receipt_id: ?string, reason: ?string, attempts: int|numeric-string, lease_token: ?string,
 *     decided_at: ?string, decided_by_subject: ?string, occurred_at: string
 * }
 */
final readonly class ReviewReconciler
{
    private const int MAX_ATTEMPTS = 10;

    public function __construct(
        private OfficeDatabase $db,
        private Clock $clock,
        private Proposals $proposals,
        private OfficeReviewNotifications $notifications,
        private ResourceDirectory $directory,
        private TextDocumentAccess $access,
        private TextProposalCompatibility $compatibility,
        private Container $container,
        private LoggerInterface $logger,
        private RestoreTenantContext $tenancy,
    ) {}

    public function run(?string $tenant, int $limit, bool $backfill = false, bool $retryFailed = false): int
    {
        $port = $this->notifications->port();
        if ($port === null) {
            return 0;
        }
        $active = RestoreTenantContext::current();
        if ($active !== null && $tenant !== null && $active !== $tenant) {
            throw new InvalidArgumentException('Review reconciliation cannot switch the active tenant.');
        }
        $tenant ??= $active;
        if ($tenant === '') {
            throw new InvalidArgumentException('Review maintenance requires a tenant.');
        }

        // Scheduled work can have a read-only host frame without hydrated queue metadata.
        // Narrow the query before claiming any leases, including on the default schedule.
        if ($tenant === null && ($host = $this->tenancy->hostResolver()) !== null) {
            $tenant = $host->current();
            if ($tenant === null) {
                if ($retryFailed || $backfill) {
                    throw new InvalidArgumentException('Review maintenance requires a tenant.');
                }

                return 0;
            }
        }

        if ($tenant === '' || ($tenant === null && ($retryFailed || $backfill))) {
            throw new InvalidArgumentException('Review maintenance requires a tenant.');
        }

        if ($tenant !== null) {
            return $this->tenancy->run($tenant, fn (): int => $this->sweep($port, $tenant, $limit, $backfill, $retryFailed));
        }

        return $this->sweep($port, null, $limit, false, false);
    }

    private function sweep(ProposalMirrorPort $port, ?string $tenant, int $limit, bool $backfill, bool $retryFailed): int
    {
        if ($retryFailed) {
            $this->queue($tenant)->where('attempts', '>=', self::MAX_ATTEMPTS)
                ->update(['attempts' => 0, 'available_at' => $this->stamp(), 'last_error' => null]);
        }
        if ($backfill && $tenant !== null) {
            $this->backfill($port, $tenant, $limit);
        }

        /** @var iterable<ProjectionRow> $waiting */
        $waiting = $this->queue($tenant)->where('reconcile_at', '<=', $this->stamp())
            ->orderBy('reconcile_at')->orderBy('id')->limit($limit)->get();
        foreach ($waiting as $row) {
            try {
                $this->tenancy->run($row->tenant_id, fn () => $this->recover($row));
            } catch (Throwable $failure) {
                // Keep the observed version eligible on the next backoff tick instead of stalling the sweep.
                $this->deferRecovery($row, $failure);
            }
        }

        $count = 0;
        while ($count < $limit && ($lease = $this->claim($tenant)) !== null) {
            $this->tenancy->run($lease->tenant_id, fn () => $this->deliver($port, $lease));
            $count++;
        }

        return $count;
    }

    /** Re-present an acknowledged terminal event after a missing edit context or a Review upgrade. */
    public function refreshHistory(string $tenant, string $proposalId): ?MirrorResult
    {
        $port = $this->notifications->port();
        if ($port === null || trim($tenant) === '' || ! Str::isUuid($proposalId) || strtolower($proposalId) !== $proposalId) {
            return null;
        }

        return $this->tenancy->run($tenant, function () use ($tenant, $proposalId, $port): ?MirrorResult {
            $pair = $this->db->transaction(function () use ($tenant, $proposalId): ?array {
                /** @var ProjectionRow|null $row */
                $row = $this->queue($tenant)->where('proposal_id', $proposalId)
                    ->whereIn('phase', ['committed', 'declined'])->whereNull('lease_token')
                    ->whereNull('last_error')->whereColumn('source_version', 'delivered_version')->first();
                if ($row === null) {
                    return null;
                }
                $proposal = $this->readProposal($tenant, $proposalId, $row);

                return $proposal !== null && $this->matches($proposal, $row) ? [$row, $proposal] : null;
            }, $tenant);
            if ($pair === null) {
                return null;
            }
            [$row, $proposal] = $pair;
            $context = $this->context($proposal, terminal: true);
            if ($context === null || ($event = $this->event($proposal, $row, $context)) === null || $event->target === null) {
                return null;
            }
            // Review serializes by proposal identity and source version. Do not rewind the delivery
            // cursor or reopen a dispatch, including on an uncertain or repeated response.
            $result = $port->project($event, $context);
            if ($result === MirrorResult::Projected) {
                $this->db->transaction(fn (): int => $this->current($row)
                    ->whereNull('lease_token')->whereColumn('source_version', 'delivered_version')
                    ->update(['delivery_result' => $result->value]), $tenant);
            }

            return $result;
        });
    }

    /** @param ProjectionRow $row */
    private function recover(stdClass $row): void
    {
        $this->db->transaction(function () use ($row): void {
            $proposal = $this->readProposal($row->tenant_id, $row->proposal_id, $row, lock: true);
            if ($proposal === null || ! $this->matches($proposal, $row)) {
                $this->current($row)->update(['reconcile_at' => null]);

                return;
            }

            $now = $this->db->clockNow($this->clock);
            if ($proposal->decision === 'pending' && new DateTimeImmutable($proposal->plan->expiresAt) <= $now) {
                $this->notifications->expire($proposal, $now);

                return;
            }
            if ($proposal->decision === 'approved') {
                $dispatchQuery = $this->db->query('ai_dispatches')->where('proposal_id', $row->proposal_id);
                $dispatch = (clone $dispatchQuery)->lockForUpdate()->first(['state', 'lease_until']);
                $lookup = $this->notifications->lookupOwnerCommand($proposal);
                $settlement = $lookup['settlement'] ?? null;
                if ($settlement?->settledAt !== null) {
                    $this->notifications->recordSettlement($proposal, $settlement, $proposal->decisionCommandId);
                    $dispatchQuery->whereIn('state', ['ready', 'leased'])->update([
                        'state' => $settlement->state === 'committed' ? 'delivered' : 'exhausted',
                        'available_at' => $this->db->utcTimestamp($now),
                        'lease_token' => null,
                        'lease_until' => null,
                    ]);

                    return;
                }
                $exhausted = ($dispatch->state ?? null) === 'exhausted';
                $expired = new DateTimeImmutable($proposal->plan->expiresAt) <= $now;
                $leased = $dispatch !== null && $dispatch->state === 'leased'
                    && $this->db->parseUtcTimestamp($dispatch->lease_until) > $now;
                if ($lookup !== null && $lookup['receiptId'] === null && $settlement === null && ($exhausted || $expired) && ! $leased) {
                    $dispatchQuery->whereIn('state', ['ready', 'leased'])->update([
                        'state' => 'exhausted',
                        'available_at' => $this->db->utcTimestamp($now),
                        'lease_token' => null,
                        'lease_until' => null,
                    ]);
                    $this->notifications->supersede(
                        $proposal, $now, $expired ? ErrorCode::ProposalExpired->value : 'dispatch_exhausted',
                    );

                    return;
                }
            }
            $this->current($row)->update(['reconcile_at' => $this->db->utcTimestamp($now->modify('+1 minute'))]);
        }, $row->tenant_id);
    }

    /** @return ProjectionRow|null */
    private function claim(?string $tenant): ?stdClass
    {
        return $this->db->transaction(function () use ($tenant): ?stdClass {
            $now = $this->db->clockNow($this->clock);
            $stamp = $this->db->utcTimestamp($now);
            $eligible = $this->queue($tenant)->whereColumn('source_version', '>', 'delivered_version')
                ->where('available_at', '<=', $stamp)
                ->where(static fn (Builder $query) => $query->whereNull('lease_token')->orWhere('lease_expires_at', '<=', $stamp));
            /** @var ProjectionRow|null $row */
            $row = (clone $eligible)->orderBy('available_at')->orderBy('id')->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $token = $this->db->newUuid();
            $updated = $eligible->where('id', $row->id)->where('source_version', $row->source_version)->update([
                'lease_token' => $token,
                'lease_expires_at' => $this->db->utcTimestamp($now->modify('+1 minute')),
            ]);
            if ($updated !== 1) {
                return null;
            }
            $row->lease_token = $token;

            return $row;
        }, $tenant);
    }

    /** @param ProjectionRow $lease */
    private function deliver(ProposalMirrorPort $port, stdClass $lease): void
    {
        try {
            $proposal = $this->db->transaction(
                fn (): ?StoredProposal => $this->readProposal($lease->tenant_id, $lease->proposal_id, $lease),
                $lease->tenant_id,
            );
            if ($proposal === null || ! $proposal->hasPayload) {
                $this->ack($lease, MirrorResult::WorkspaceOnly, 'proposal_payload_unavailable');

                return;
            }

            if (! $this->matches($proposal, $lease)) {
                $this->ack($lease, MirrorResult::IdentityMismatch, null);

                return;
            }

            $phase = $this->mirrorPhase($lease);
            $context = $this->context($proposal, $phase->terminal());
            $event = $this->event($proposal, $lease, $context);
            $result = $event === null ? MirrorResult::WorkspaceOnly : $port->project($event, $context);
            $this->ack($lease, $result, $event === null ? 'historical_evidence_unavailable' : null);
        } catch (OfficeException $failure) {
            if ($failure->errorCode === ErrorCode::ProjectionPending) {
                $this->defer($lease);
            } else {
                $this->fail($lease, $failure->errorCode->value);
            }
        } catch (DocumentStatePendingException) {
            $this->defer($lease);
        } catch (PDOException) {
            $this->fail($lease, 'storage_unavailable');
        } catch (Throwable $failure) {
            $this->logger->error('Office Review delivery failed unexpectedly.', [
                'id' => $lease->id,
                'tenant' => $lease->tenant_id,
                'proposal_id' => $lease->proposal_id,
                'source_version' => $lease->source_version,
                'exception' => $failure,
            ]);
            $this->fail($lease, 'unexpected');
        }
    }

    /** @param ProjectionRow $lease */
    private function ack(stdClass $lease, MirrorResult $result, ?string $reason): void
    {
        $mismatch = $result === MirrorResult::IdentityMismatch;
        $values = [
            'lease_token' => null,
            'lease_expires_at' => null,
            'available_at' => null,
            'last_error' => $mismatch ? $result->value : $reason,
        ];
        if (! $mismatch) {
            $values['delivered_version'] = $lease->source_version;
            if ($result !== MirrorResult::AlreadyApplied) {
                $values['delivery_result'] = $result->value;
            }
        }
        $changed = $this->leased($lease)->update($values);
        if ($changed === 1 && ($mismatch || $reason !== null)) {
            $this->diagnostic($lease, $mismatch ? $result->value : $reason);
        }
    }

    /** @param ProjectionRow $row */
    private function deferRecovery(stdClass $row, Throwable $failure): void
    {
        $delay = min(300, 2 ** min(max(0, (int) $row->attempts) + 1, 9));
        $now = $this->db->clockNow($this->clock);
        $next = $this->db->utcTimestamp($now->modify("+{$delay} seconds"));
        if (! $failure instanceof PDOException) {
            $this->logger->error('Office Review settlement lookup failed unexpectedly.', [
                'id' => $row->id,
                'tenant' => $row->tenant_id,
                'exception' => $failure,
            ]);
        } else {
            $this->logger->warning('Office Review settlement lookup failed.', ['id' => $row->id, 'tenant' => $row->tenant_id]);
        }
        try {
            $this->tenancy->run(
                $row->tenant_id,
                fn (): int => $this->current($row)->where('reconcile_at', '<=', $this->db->utcTimestamp($now))->update(['reconcile_at' => $next]),
            );
        } catch (Throwable) {
            // Best effort: the sweep continues to later rows even if the DB connection is degraded.
        }
    }

    /** @param ProjectionRow $lease */
    private function defer(stdClass $lease): void
    {
        $this->leased($lease)->update([
            'available_at' => $this->db->utcTimestamp($this->db->clockNow($this->clock)->modify('+10 seconds')),
            'lease_token' => null,
            'lease_expires_at' => null,
        ]);
    }

    /** @param ProjectionRow $lease */
    private function fail(stdClass $lease, string $reason): void
    {
        $attempts = (int) $lease->attempts + 1;
        $delay = min(300, 2 ** $attempts);
        $changed = $this->leased($lease)->update([
            'attempts' => $attempts,
            'last_error' => $reason,
            'available_at' => $attempts >= self::MAX_ATTEMPTS ? null : $this->db->utcTimestamp($this->db->clockNow($this->clock)->modify("+{$delay} seconds")),
            'lease_token' => null,
            'lease_expires_at' => null,
        ]);
        if ($changed === 1 && $attempts === self::MAX_ATTEMPTS) {
            $this->diagnostic($lease, $reason);
        }
    }

    /** @param ProjectionRow $row */
    private function diagnostic(stdClass $row, ?string $reason): void
    {
        $this->logger->warning('Office Review projection needs attention.', [
            'id' => $row->id, 'tenant' => $row->tenant_id, 'proposal_id' => $row->proposal_id,
            'source_version' => $row->source_version, 'reason' => $reason,
        ]);
    }

    /** @param ProjectionRow $row */
    private function leased(stdClass $row): Builder
    {
        return $this->current($row)->where('lease_token', $row->lease_token);
    }

    /** @param ProjectionRow $row */
    private function current(stdClass $row): Builder
    {
        return $this->queue($row->tenant_id)->where('id', $row->id)->where('source_version', $row->source_version);
    }

    private function queue(?string $tenant): Builder
    {
        return $this->db->query(OfficeReviewNotifications::TABLE)
            ->when($tenant !== null, static fn (Builder $query) => $query->where('tenant_id', $tenant));
    }

    private function stamp(): string
    {
        return $this->db->utcTimestamp($this->db->clockNow($this->clock));
    }

    /** @param ProjectionRow|null $scope */
    private function readProposal(string $tenant, string $proposalId, ?stdClass $scope = null, bool $lock = false): ?StoredProposal
    {
        $query = $this->db->query('ai_proposals')->where('tenant_id', $tenant)->where('proposal_id', $proposalId);
        if ($scope !== null) {
            $query->where('project_scope', $scope->project_scope)->where('resource_id', $scope->resource_id)
                ->where('effective_subject', $scope->initiator_subject);
        }
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        return $row === null ? null : $this->proposals->hydrateFromHeadersInTransaction([$row])[0];
    }

    /** @param ProjectionRow $row */
    private function matches(StoredProposal $proposal, stdClass $row): bool
    {
        $plan = $proposal->plan;

        return $proposal->hasPayload && $this->notifications->eligible($plan) && $plan->ownerKey === $row->owner_key
            && hash_equals($row->fingerprint, bin2hex(RequestFingerprint::of($plan->command, $plan->proposalId, $plan->digest)));
    }

    private function initiator(StoredProposal $proposal): ?CallContext
    {
        if (! $this->container->bound(ApprovedCommandContextResolver::class) || $proposal->tenantId === null) {
            return null;
        }
        $initiator = $this->container->make(ApprovedCommandContextResolver::class)->resolve($proposal->tenantId, $proposal->plan->proposalId);
        if ($initiator === null || $initiator->tenantId !== $proposal->tenantId
            || $initiator->projectScope !== $proposal->projectScope || $initiator->effectiveSubject !== $proposal->effectiveSubject) {
            return null;
        }

        return $initiator;
    }

    private function context(StoredProposal $proposal, bool $terminal): ?DriveContext
    {
        $initiator = $this->initiator($proposal);
        if ($initiator === null) {
            return null;
        }
        $resource = $this->directory->findAccessible($initiator, $proposal->plan->resourceId, 'edit');
        if ($resource === null) {
            return null;
        }
        try {
            if (! $terminal && ($reason = $this->compatibility->incompatibility($initiator, $proposal)) !== null) {
                if (in_array($reason, [ErrorCode::ProjectionPending, ErrorCode::TemporarilyUnavailable], true)) {
                    throw new OfficeException($reason);
                }

                return null;
            }

            return $this->access->drive($initiator, $resource)->extension(DriveDocumentMutation::class)->context();
        } catch (OfficeException $failure) {
            if ($failure->errorCode === ErrorCode::ResourceUnavailable) {
                return null;
            }

            throw $failure;
        }
    }

    /** @param ProjectionRow $row */
    private function mirrorPhase(stdClass $row): MirrorPhase
    {
        if ($row->phase === 'superseded') {
            return $row->reason === ErrorCode::ProposalExpired->value ? MirrorPhase::Expired : MirrorPhase::Unavailable;
        }

        return MirrorPhase::from($row->phase);
    }

    /** @param ProjectionRow $row */
    private function event(StoredProposal $proposal, stdClass $row, ?DriveContext $context): ?OfficeMirrorState
    {
        $plan = $proposal->plan;
        $facts = $plan->preconditions;
        $phase = $this->mirrorPhase($row);
        $occurredAt = $this->db->parseUtcTimestamp($row->occurred_at);
        $decidedAt = $this->db->parseUtcTimestamp($row->decided_at);
        if (! is_string($facts['document_id'] ?? null) || ! is_int($facts['schema'] ?? null) || $occurredAt === null
            || (in_array($phase, [MirrorPhase::Committed, MirrorPhase::Declined, MirrorPhase::Approved], true)
                && ($decidedAt === null || $row->decided_by_subject === null))) {
            return null;
        }

        $target = null;
        if ($context !== null && is_string($facts['block_id'] ?? null) && is_string($facts['expected'] ?? null)
            && is_string($facts['replacement'] ?? null) && is_int($facts['start_utf16'] ?? null) && is_int($facts['length_utf16'] ?? null)) {
            $target = new MirrorTextTarget(
                $facts['block_id'], $facts['start_utf16'], $facts['start_utf16'] + $facts['length_utf16'],
                $facts['expected'], $facts['replacement'],
            );
        }

        $actor = $context?->actor->ref();
        $legacyAuthor = $actor?->type === null || $actor->id === null ? null
            : str_replace(['%', ':'], ['%25', '%3A'], $actor->type)
                .':'.str_replace(['%', ':'], ['%25', '%3A'], (string) $actor->id);

        // A decision can predate execution. Only a settled owner command establishes the
        // executor, under the effective subject of the immutable route (never the queue user).
        $evidence = [];
        if (property_exists(OfficeMirrorState::class, 'executorSubject')) {
            $settled = $phase === MirrorPhase::Committed && $row->receipt_id !== null && $row->command_id !== null;
            $evidence = [
                $settled ? self::identifier($row->initiator_subject) : null,
                $decidedAt !== null ? self::identifier($proposal->decisionCommandId) : null,
                $settled ? self::identifier($row->command_id) : null,
            ];
        }

        return new OfficeMirrorState(
            $row->tenant_id, $row->project_scope, $row->resource_id, $facts['document_id'], $row->proposal_id,
            (int) $row->source_version, $phase, $row->initiator_subject, $row->decided_by_subject, $decidedAt,
            $occurredAt, $plan->base->generation, $plan->base->position, $facts['schema'], $plan->digest, $row->receipt_id, $target,
            $row->reason, $legacyAuthor, ...$evidence,
        );
    }

    private static function identifier(?string $value): ?string
    {
        // Match Review's v1 identifier contract, including morph class names and opaque Unicode IDs.
        return $value !== null && trim($value) !== '' && strlen($value) <= 255
            && preg_match('/[\x00-\x1f\x7f]/u', $value) === 0 ? $value : null;
    }

    private function backfill(ProposalMirrorPort $port, string $tenant, int $limit): void
    {
        $checkpoint = $this->db->query('ai_review_backfills')->where('tenant_id', $tenant);
        $this->db->query('ai_review_backfills')->insertOrIgnore(['tenant_id' => $tenant]);
        /** @var string|null $cursor */
        $cursor = (clone $checkpoint)->value('legacy_cursor');

        do {
            $page = $port->scanLegacyProposals($tenant, $cursor, $limit);
            foreach ($page->items as $key) {
                $row = $this->initialize($tenant, $key->proposalId);
                $proposal = $row === null ? null : $this->readProposal($tenant, $key->proposalId, $row);
                $context = $proposal === null ? null : $this->context($proposal, $this->mirrorPhase($row)->terminal());
                $event = $proposal === null || $context === null ? null : $this->event($proposal, $row, $context);
                $result = $event === null ? LegacyAttachResult::ScopeMismatch : $port->attachLegacySuggestion($key, $event);
                if ($result !== LegacyAttachResult::Attached) {
                    $this->logger->warning('Office Review legacy attachment failed.', [
                        'tenant' => $tenant, 'suggestion_id' => $key->suggestionId, 'proposal_id' => $key->proposalId, 'reason' => $result->value,
                    ]);
                    if ($row !== null && in_array($result, [LegacyAttachResult::Duplicate, LegacyAttachResult::ScopeMismatch], true)) {
                        $this->current($row)->update(['available_at' => null, 'last_error' => 'mirror_identity_mismatch']);
                    }
                }
                $this->checkpoint($checkpoint, 'legacy_cursor', $key->suggestionId);
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        $cursor = (clone $checkpoint)->value('proposal_cursor');
        do {
            /** @var Collection<int, string> $ids */
            $ids = $this->db->query('ai_proposals')->where('tenant_id', $tenant)->where('command_name', ReplaceExact::COMMAND)
                ->where('approval_mode', 'human')->when($cursor !== null, static fn (Builder $query) => $query->where('proposal_id', '>', $cursor))
                ->orderBy('proposal_id')->limit($limit)->pluck('proposal_id');
            foreach ($ids as $id) {
                $this->initialize($tenant, $id);
                $this->checkpoint($checkpoint, 'proposal_cursor', $id);
                $cursor = $id;
            }
        } while ($ids->count() === $limit);
    }

    private function checkpoint(Builder $checkpoint, string $column, string $cursor): void
    {
        (clone $checkpoint)->where(static fn (Builder $query) => $query->whereNull($column)->orWhere($column, '<', $cursor))
            ->update([$column => $cursor]);
    }

    /** @return ProjectionRow|null */
    private function initialize(string $tenant, string $id): ?stdClass
    {
        return $this->db->transaction(function () use ($tenant, $id): ?stdClass {
            $proposal = $this->readProposal($tenant, $id, lock: true);
            if ($proposal === null || ! $proposal->hasPayload || ! $this->notifications->eligible($proposal->plan)) {
                return null;
            }
            $query = $this->notifications->forProposal($proposal);
            /** @var ProjectionRow|null $row */
            $row = (clone $query)->first();
            if ($row !== null) {
                return $row;
            }
            if ($this->context($proposal, terminal: true) === null) {
                return null;
            }

            $phase = match ($proposal->decision) {
                'rejected' => 'declined',
                'approved' => 'approved',
                default => 'prepared',
            };
            $settlement = $phase === 'approved' ? $this->notifications->ownerCommand($proposal) : null;
            $at = $phase === 'prepared' ? $proposal->createdAt : $proposal->decidedAt;
            $receipt = null;
            $reason = null;
            if ($settlement?->settledAt !== null) {
                $phase = OfficeReviewNotifications::settlementPhase($settlement);
                $at = $settlement->settledAt;
                $receipt = $settlement->receiptId;
                $reason = $settlement->reason?->value;
            }
            $expiredBeforeBackfill = $phase === 'prepared' && new DateTimeImmutable($proposal->plan->expiresAt) <= $this->db->clockNow($this->clock);
            if ($at === null || $expiredBeforeBackfill) {
                $this->logger->warning('Office Review backfill lacks a recorded transition time.', [
                    'tenant' => $tenant, 'proposal_id' => $id, 'result' => 'workspace_only',
                ]);

                return null;
            }
            $this->notifications->backfill($proposal, $phase, $at, $receipt, $reason);

            /** @var ProjectionRow|null $created */
            $created = $query->first();

            return $created;
        }, $tenant);
    }
}

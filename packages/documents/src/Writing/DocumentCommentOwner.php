<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Writing;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\GuardedCommandOwner;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\TextVerificationEvidence;
use Vaulter\Ai\Core\Data\BoundOwnerRoute;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\BinaryExpression;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Protocol\RequestFingerprint;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Documents\Contracts\OfficeSettlementReader;
use Vaulter\Ai\Documents\Data\OwnerCommandState;
use Vaulter\Ai\Documents\Host\TextDocumentAccess;
use Vaulter\Ai\Documents\Persistence\TextCommands;
use Vaulter\Ai\Documents\Persistence\VaulterTransactionRunner;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Data\Comments\AddCommentInput;
use Vaulter\Documents\Data\Snapshots\CommentSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\CommentNotFoundException;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Events\EventRecorder;
use Vaulter\Exceptions\Idempotency\IdempotencyKeyReusedException;
use Vaulter\ValueObjects\Events\EventScope;

/**
 * Domain owner executing idempotent anchored comments across snapshot and journal text documents.
 */
final readonly class DocumentCommentOwner implements GuardedCommandOwner, OfficeSettlementReader, TextVerificationEvidence
{
    public const string KEY = 'documents.comment@1';

    private const string EVIDENCE_PROFILE = 'comment_persisted';

    public function __construct(
        private ResourceDirectory $directory,
        private TextDocumentAccess $access,
        private DocumentsManager $documents,
        private TextCommands $commands,
        private VaulterTransactionRunner $txRunner,
        private VaulterDatabase $owner,
        private DatabaseOptions $tables,
        private OfficeDatabase $db,
        private PayloadCipher $cipher,
        private EventRecorder $events,
        private Clock $clock,
        private ?RunAuthority $authority = null,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function supports(string $command, ?string $writeMode = null): bool
    {
        return $command === AddComment::COMMAND
            && ($writeMode === null || in_array($writeMode, ['snapshot', 'journal'], true));
    }

    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
    {
        return $this->commitGuarded($scope, $plan, static function (): void {});
    }

    public function commitGuarded(CommandScope $scope, PreparedPlan $plan, Closure $assertCanCommit): CommandOutcome
    {
        $resource = $this->directory->findAccessible($scope->context, $scope->resourceId, 'comment');
        if ($resource === null || $resource->resourceType !== ResourceType::Text) {
            throw OfficeException::resourceUnavailable();
        }

        $rawCitation = $plan->preconditions['citation'] ?? null;
        $citation = null;
        if (is_array($rawCitation)) {
            $citation = [];
            foreach ($rawCitation as $k => $v) {
                if (is_string($k)) {
                    $citation[$k] = $v;
                }
            }
        }
        $this->assertCitationAccessible($scope->context, $citation);

        $drive = $this->access->drive($scope->context, $resource);
        $driveCtx = $drive->extension(DriveDocumentMutation::class)->context();

        return $this->txRunner->run($this->owner->connection(), function (Connection $db) use ($drive, $driveCtx, $resource, $scope, $plan, $assertCanCommit, $citation): CommandOutcome {
            $fingerprint = RequestFingerprint::of($plan->command, $plan->proposalId, $plan->digest);
            $existing = $this->commands->outcome($db, $scope, $plan->proposalId, $fingerprint);
            if ($existing !== null) {
                return $existing;
            }
            $assertCanCommit();
            if (isset($citation['comparison'])) {
                $this->lockEstimate($scope->context, $resource, $citation);
            }

            $meta = $this->access->metadata($scope->context, $resource);
            $conditions = $plan->preconditions;

            try {
                if ($conditions === [] || new DateTimeImmutable($plan->expiresAt) <= $this->clock->now()) {
                    throw new OfficeException(ErrorCode::ProposalExpired);
                }
                if (! $this->supports($plan->command, $meta->writeMode)
                    || $meta->generation !== $plan->base->generation) {
                    throw OfficeException::generationChanged();
                }
                if ($meta->schemaVersion !== ($conditions['schema'] ?? null)) {
                    throw OfficeException::schemaChanged();
                }
                if (isset($citation['comparison']) && ($conditions['write_mode'] ?? null) !== $meta->writeMode) {
                    throw OfficeException::scopeChanged();
                }
                $marker = $this->access->commentMarker($scope->context, $resource, $meta);
                if ($marker->position < $plan->base->position) {
                    throw OfficeException::projectionPending();
                }

                $blockId = is_string($conditions['block_id'] ?? null) ? $conditions['block_id'] : '';
                $body = is_string($conditions['body'] ?? null) ? $conditions['body'] : '';
                $parentId = is_string($conditions['parent_id'] ?? null) && $conditions['parent_id'] !== '' ? $conditions['parent_id'] : null;
                $excerpt = is_string($conditions['excerpt'] ?? null) && $conditions['excerpt'] !== '' ? $conditions['excerpt'] : null;
                $anchorDigest = is_string($conditions['anchor_digest'] ?? null) ? $conditions['anchor_digest'] : '';
                if ($blockId === '' || $body === '' || $anchorDigest === '') {
                    throw OfficeException::preconditionFailed();
                }

                $snapshot = $this->access->content($scope->context, $resource);
                $docArray = $snapshot->content->toArray();
                $protection = ContentProtectionPolicy::resolve($scope->context, $resource);
                if (! $protection->isEmpty()) {
                    $found = RichTextBlockExtractor::findBlockWithAncestors($docArray, $blockId);
                    if ($found !== null && $protection->modeForPath([...$found['ancestors'], $found['rawBlock']]) === 'hidden') {
                        throw OfficeException::resourceUnavailable();
                    }
                }
                [, $block] = TextReplacement::find($docArray, $blockId);
                if (isset($citation['comparison']) && TextReplacement::identity($block) !== ($conditions['block_identity'] ?? null)) {
                    throw OfficeException::preconditionFailed();
                }

                $anchor = array_filter([
                    'block_id' => $blockId,
                    'excerpt' => $excerpt,
                    'citation' => $citation,
                    'command_id' => $scope->commandId,
                    'anchor_digest' => $anchorDigest,
                ], static fn (mixed $v): bool => $v !== null);

                $comment = $this->documents->comments($drive->withIdempotencyKey($scope->commandId))->add(
                    $scope->resourceId,
                    new AddCommentInput(body: $body, parentId: $parentId, anchor: $anchor),
                );
            } catch (OfficeException $failure) {
                if ($failure->errorCode === ErrorCode::ProjectionPending) {
                    throw $failure;
                }
                $outcome = new CommandOutcome($scope->commandId, 'rejected', reason: $failure->errorCode);
                $this->commands->record($db, $scope, $plan->proposalId, $fingerprint, $meta->documentId, $outcome);

                return $outcome;
            } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException) {
                throw OfficeException::resourceUnavailable();
            } catch (ProfileRestrictionException) {
                throw OfficeException::unsupportedContent();
            } catch (CommentNotFoundException) {
                $outcome = new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::PreconditionFailed);
                $this->commands->record($db, $scope, $plan->proposalId, $fingerprint, $meta->documentId, $outcome);

                return $outcome;
            } catch (IdempotencyKeyReusedException) {
                throw new OfficeException(ErrorCode::IdempotencyConflict);
            }

            $receipt = (string) Str::uuid7();
            $outcome = new CommandOutcome($scope->commandId, 'committed', $receipt, $marker);
            $this->commands->record($db, $scope, $plan->proposalId, $fingerprint, $meta->documentId, $outcome);

            $this->recordEvidence($db, $scope, $receipt, $marker, [
                'comment_id' => $comment->id,
                'block_id' => $blockId,
                'expected_body' => $body,
                'accepted_body' => $comment->body,
                'accepted_anchor_digest' => $comment->anchor['anchor_digest'] ?? null,
                'body_sha256' => hash('sha256', $body),
                'anchor_digest' => $anchorDigest,
                'citation' => $citation,
            ]);

            $this->events->record(new TextCommandCommitted(
                new EventScope($driveCtx->operation->tenant->id, $driveCtx->operation->scope->id, $scope->context->profile),
                $scope->resourceId, $scope->commandId, $receipt, $marker, $driveCtx,
            ));

            return $outcome;
        }, tenantId: $scope->context->tenantId);
    }

    public function lookup(BoundOwnerRoute $bound): ?OwnerCommandState
    {
        return $this->commands->lookup($bound);
    }

    public function status(CommandScope $scope): CommandOutcome
    {
        $this->access->resource($scope->context, $scope->resourceId);

        return $this->commands->findOutcome($scope) ?? new CommandOutcome($scope->commandId, 'running');
    }

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
    {
        $resource = $this->access->resource($context, $resourceId);
        $receipt = $this->commands->findCommittedReceipt($context, $resourceId, $receiptId)
            ?? throw OfficeException::resourceUnavailable();
        $marker = $receipt['marker'];
        $evidence = $this->loadEvidence($context, $resourceId, $receiptId, $marker);

        $commentId = $evidence['comment_id'] ?? null;
        $expectedBody = $evidence['expected_body'] ?? null;
        $expectedHash = $evidence['body_sha256'] ?? null;
        $expectedDigest = $evidence['anchor_digest'] ?? null;
        if (! is_string($commentId) || ! is_string($expectedBody) || ! is_string($expectedHash) || ! is_string($expectedDigest)) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }

        if ($mode === 'current') {
            $meta = $this->access->metadata($context, $resource);
            if ($meta->generation > $marker->generation) {
                throw OfficeException::generationChanged();
            }
            $current = $this->access->commentMarker($context, $resource, $meta);
            if ($meta->generation < $marker->generation || $current->position < $marker->position) {
                throw OfficeException::temporarilyUnavailable();
            }
            if ((string) $receipt['document_id'] !== $meta->documentId) {
                throw OfficeException::resourceUnavailable();
            }
            $marker = $current;
        }

        $citation = is_array($evidence['citation'] ?? null) ? $evidence['citation'] : null;
        if ($citation !== null) {
            $id = $citation['resource_id'] ?? null;
            if (! is_string($id) || $this->directory->findAccessible($context, $id, 'view') === null) {
                throw OfficeException::resourceUnavailable();
            }
        }

        if ($mode === 'at_commit' && is_string($evidence['accepted_body'] ?? null)) {
            $actualBody = $evidence['accepted_body'];
            $anchorDigest = $evidence['accepted_anchor_digest'] ?? null;
            $actualId = $commentId;
            $sourceMatches = true;
        } else {
            // Older receipts only stored the expectation. Preserve their live lookup.
            $comment = $this->findComment($context, $resource, $commentId);
            $actualBody = $comment?->body ?? '';
            $actualId = $comment?->id ?? $commentId;
            $anchorDigest = $comment->anchor['anchor_digest'] ?? null;
            $sourceMatches = $mode !== 'current' || $citation === null
                || $this->authority?->citationCurrent($context, $citation) === true;
        }
        $bodyMatches = hash_equals($expectedHash, hash('sha256', $actualBody));
        $anchorMatches = $anchorDigest === $expectedDigest && $sourceMatches;

        return (object) [
            'receipt_id' => $receiptId,
            'mode' => $mode,
            'outcome' => ($bodyMatches && $anchorMatches) ? 'passed' : 'failed',
            'marker' => $marker->toStdClass(),
            'checks' => [
                (object) ['name' => 'text_exact', 'passed' => $bodyMatches, 'actual' => $actualBody],
                (object) ['name' => 'marks', 'passed' => $anchorMatches, 'actual' => [$actualId, is_string($anchorDigest) ? $anchorDigest : 'missing']],
            ],
        ];
    }

    /** @return array{text_exact: string, marks: list<string>} */
    public function expectedTextChecks(CallContext $context, string $resourceId, string $receiptId, Marker $marker): array
    {
        $this->access->resource($context, $resourceId);
        $evidence = $this->loadEvidence($context, $resourceId, $receiptId, $marker);
        $body = $evidence['expected_body'] ?? null;
        $commentId = $evidence['comment_id'] ?? null;
        $anchorDigest = $evidence['anchor_digest'] ?? null;
        if (! is_string($body) || ! is_string($commentId) || ! is_string($anchorDigest)) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }

        return ['text_exact' => $body, 'marks' => [$commentId, $anchorDigest]];
    }

    /** @param array<string,mixed> $citation */
    private function lockEstimate(CallContext $context, ResourceEntry $target, array $citation): void
    {
        $id = $citation['resource_id'] ?? null;
        $expected = $citation['revision_marker'] ?? null;
        $source = is_string($id) ? $this->directory->findAccessible($context, $id) : null;
        if ($source === null || $source->resourceType !== ResourceType::Sheet || ! is_array($expected)) {
            throw OfficeException::resourceUnavailable();
        }
        // The costly checkpoint comparison ran before taking these locks. Lock in
        // node order, fence the workbook head and then read the current block.
        $resources = [$target, $source];
        usort($resources, static fn (ResourceEntry $a, ResourceEntry $b): int => strcmp($a->resourceId, $b->resourceId));
        try {
            foreach ($resources as $resource) {
                $documents = $this->documents->in($this->access->drive($context, $resource));
                if (! method_exists($documents, 'lockForRelatedWrite')) {
                    throw OfficeException::unsupportedContent();
                }
                $documents->lockForRelatedWrite($resource->resourceId);
            }
            $head = $this->access->metadata($context, $source);
            if ($head->generation !== ($expected['generation'] ?? null) || $head->stateVersion !== ($expected['position'] ?? null)) {
                throw OfficeException::scopeChanged();
            }
        } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException|ProfileRestrictionException) {
            throw OfficeException::resourceUnavailable();
        }
    }

    /** @param array<string, mixed>|null $citation */
    private function assertCitationAccessible(CallContext $context, ?array $citation): void
    {
        if ($citation === null) {
            return;
        }

        $resourceId = is_string($citation['resource_id'] ?? null) ? $citation['resource_id'] : '';
        $kind = is_string($citation['kind'] ?? null) ? $citation['kind'] : '';
        $cited = $resourceId !== '' ? $this->directory->findAccessible($context, $resourceId, 'view') : null;
        if ($cited === null
            || ($kind === 'sheet_ref' && $cited->resourceType !== ResourceType::Sheet)
            || ($kind === 'document_block' && $cited->resourceType !== ResourceType::Text)) {
            throw OfficeException::resourceUnavailable();
        }
    }

    private function findComment(CallContext $context, ResourceEntry $resource, string $commentId): ?CommentSnapshot
    {
        $comments = $this->documents->comments($this->access->drive($context, $resource));
        $cursor = null;
        do {
            try {
                $page = $comments->list($resource->resourceId, new ListOptions(perPage: 100, cursor: $cursor));
            } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException) {
                return null;
            }
            foreach ($page->items as $item) {
                if ($item->id === $commentId) {
                    return $item;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return null;
    }

    /** @param array<string, mixed> $evidence */
    private function recordEvidence(Connection $connection, CommandScope $scope, string $receiptId, Marker $marker, array $evidence): void
    {
        $encrypted = $this->cipher->encrypt($evidence, $this->aad($scope->context, $scope->resourceId, $receiptId, $marker));
        $driver = $connection->getDriverName();
        $connection->table($this->evidenceTable())->insert([
            'receipt_id' => $receiptId,
            'profile' => self::EVIDENCE_PROFILE,
            'key_id' => $encrypted['key_id'],
            'encrypted_evidence' => BinaryExpression::forDriver($driver, $encrypted['ciphertext']),
            'expires_at' => $this->db->utcTimestamp($this->clock->now()->modify('+24 hours'), $driver),
        ]);
    }

    /** @return array<string, mixed> */
    private function loadEvidence(CallContext $context, string $resourceId, string $receiptId, Marker $marker): array
    {
        $row = $this->owner->connection()->table($this->evidenceTable())->where('receipt_id', $receiptId)
            ->where('profile', self::EVIDENCE_PROFILE)->first();
        $expires = $row === null ? null : $this->db->parseUtcTimestamp(QueryRecord::raw($row, 'expires_at'));
        if ($row === null || $expires === null || $expires <= $this->clock->now()) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }

        try {
            return $this->cipher->decrypt(
                QueryRecord::str($row, 'key_id'),
                $this->db->decodeBinary(QueryRecord::raw($row, 'encrypted_evidence')),
                $this->aad($context, $resourceId, $receiptId, $marker),
            );
        } catch (RuntimeException $error) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable, previous: $error);
        }
    }

    private function evidenceTable(): string
    {
        return $this->tables->table('ai_text_command_evidence');
    }

    /** @return list<string> */
    private function aad(CallContext $context, string $resourceId, string $receiptId, Marker $marker): array
    {
        return [
            $this->evidenceTable(), $context->tenantId, $context->projectScope, $context->effectiveSubject,
            $resourceId, $receiptId, self::EVIDENCE_PROFILE, (string) $marker->generation, (string) $marker->position,
        ];
    }
}

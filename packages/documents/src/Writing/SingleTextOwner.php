<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Writing;

use Closure;
use DateTimeImmutable;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\GuardedCommandOwner;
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
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Protocol\RequestFingerprint;
use Vaulter\Ai\Documents\Commands\DeleteBlock;
use Vaulter\Ai\Documents\Commands\InsertBlock;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Contracts\OfficeSettlementReader;
use Vaulter\Ai\Documents\Data\OwnerCommandState;
use Vaulter\Ai\Documents\Host\TextDocumentAccess;
use Vaulter\Ai\Documents\Persistence\TextCommands;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\Contracts\LockedDocumentMutation;
use Vaulter\Documents\Exceptions\DocumentContentDegradedException;
use Vaulter\Documents\Exceptions\DocumentStateTooLargeException;
use Vaulter\Documents\Exceptions\DocumentTypeUnavailableException;
use Vaulter\Documents\Exceptions\InvalidDocumentContentException;
use Vaulter\Documents\Types\DocumentTypeRegistry;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Events\EventRecorder;
use Vaulter\ValueObjects\Events\EventScope;

final readonly class SingleTextOwner implements GuardedCommandOwner, OfficeSettlementReader, TextVerificationEvidence
{
    public const string KEY = 'documents.single_text@1';

    public function __construct(
        private TextDocumentAccess $access,
        private TextCommands $commands,
        private TextVerifier $verifier,
        private DocumentTypeRegistry $types,
        private EventRecorder $events,
        private Clock $clock,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function supports(string $command, ?string $writeMode = null): bool
    {
        return in_array($command, [ReplaceExact::COMMAND, InsertBlock::COMMAND, DeleteBlock::COMMAND], true)
            && ($writeMode === null || $writeMode === 'snapshot');
    }

    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
    {
        return $this->commitGuarded($scope, $plan, static function (): void {});
    }

    public function commitGuarded(CommandScope $scope, PreparedPlan $plan, Closure $assertCanCommit): CommandOutcome
    {
        $resource = $this->access->resource($scope->context, $scope->resourceId);
        try {
            return $this->access->drive($scope->context, $resource)->extension(DriveDocumentMutation::class)->run(
                $scope->resourceId,
                fn (LockedDocumentMutation $locked, DriveContext $drive): CommandOutcome => $this->decideLocked($locked, $drive, $resource, $scope, $plan, $assertCanCommit),
            );
        } catch (NodeNotFoundException) {
            throw OfficeException::resourceUnavailable();
        } catch (DocumentContentDegradedException|DocumentTypeUnavailableException|InvalidDocumentContentException) {
            throw OfficeException::unsupportedContent();
        } catch (DocumentStateTooLargeException) {
            throw OfficeException::limitExceeded();
        }
    }

    /** @param Closure(): void $assertCanCommit */
    private function decideLocked(
        LockedDocumentMutation $locked,
        DriveContext $drive,
        ResourceEntry $resource,
        CommandScope $scope,
        PreparedPlan $plan,
        Closure $assertCanCommit,
    ): CommandOutcome {
        $db = $locked->connection();
        $fingerprint = RequestFingerprint::of($plan->command, $plan->proposalId, $plan->digest);
        $existing = $this->commands->outcome($db, $scope, $plan->proposalId, $fingerprint);
        if ($existing !== null) {
            return $existing;
        }
        $assertCanCommit();

        $state = $locked->snapshot();
        $conditions = $plan->preconditions;
        $type = $this->types->find($state->type);

        try {
            if ($conditions === [] || new DateTimeImmutable($plan->expiresAt) <= $this->clock->now()) {
                throw new OfficeException(ErrorCode::ProposalExpired);
            }
            if ($state->writeMode !== 'snapshot' || $state->writeMode !== ($conditions['write_mode'] ?? null)
                || $state->generation !== $plan->base->generation) {
                throw OfficeException::generationChanged();
            }
            if ($state->type !== ($conditions['type'] ?? null) || $state->schemaVersion !== ($conditions['schema'] ?? null)
                || $type?->schemaVersion() !== $state->schemaVersion) {
                throw OfficeException::schemaChanged();
            }
            if ($state->pending || $state->position < $plan->base->position) {
                throw OfficeException::projectionPending();
            }
            if (! $state->content instanceof TipTapContent) {
                throw OfficeException::unsupportedContent();
            }
            $document = $state->content->toArray();
            $protection = ContentProtectionPolicy::resolve($scope->context, $resource);
            $applied = match ($plan->command) {
                ReplaceExact::COMMAND => $this->applyReplaceExact($document, $conditions, $protection),
                InsertBlock::COMMAND => $this->applyInsertBlock($document, $conditions, $protection),
                DeleteBlock::COMMAND => $this->applyDeleteBlock($document, $conditions, $protection),
                default => throw OfficeException::unsupportedContent(),
            };
            $content = $type->codec()->decode($applied['document'], $state->schemaVersion);
        } catch (OfficeException $failure) {
            if ($failure->errorCode === ErrorCode::ProjectionPending) {
                throw $failure;
            }
            $outcome = new CommandOutcome($scope->commandId, 'rejected', reason: $failure->errorCode);
            $this->commands->record($db, $scope, $plan->proposalId, $fingerprint, $state->documentId, $outcome);

            return $outcome;
        }

        $after = $locked->replace($content, $state->position);
        $receipt = (string) Str::uuid7();
        $marker = new Marker($after->generation, $after->position);
        $outcome = new CommandOutcome($scope->commandId, 'committed', $receipt, $marker);
        $this->commands->record($db, $scope, $plan->proposalId, $fingerprint, $after->documentId, $outcome);

        $evidence = $applied['evidence'];
        $rawBlockId = $evidence['block_id'] ?? '';
        $targetBlockId = is_string($rawBlockId) ? $rawBlockId : '';
        if ($plan->command === DeleteBlock::COMMAND) {
            if (in_array($targetBlockId, TextReplacement::extractBlockIds($after->content->toArray()), true)) {
                throw OfficeException::preconditionFailed('delete_failed');
            }
            $evidence['block'] = [];
        } else {
            [, $committedBlock] = TextReplacement::find($after->content->toArray(), $targetBlockId);
            $evidence['block'] = $committedBlock;
        }

        $this->verifier->record($db, $scope, $receipt, $marker, $evidence);
        $this->events->record(new TextCommandCommitted(
            new EventScope($drive->operation->tenant->id, $drive->operation->scope->id, $scope->context->profile),
            $scope->resourceId, $scope->commandId, $receipt, $marker, $drive,
        ));

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $conditions
     * @return array{document: array<string, mixed>, evidence: array<string, mixed>}
     */
    private function applyReplaceExact(array $document, array $conditions, ContentProtectionPolicy $protection): array
    {
        $blockId = $conditions['block_id'] ?? null;
        $expected = $conditions['expected'] ?? null;
        $replacement = $conditions['replacement'] ?? null;
        if (! is_string($blockId) || ! is_string($expected) || $expected === '' || ! is_string($replacement)) {
            throw OfficeException::preconditionFailed();
        }

        RichTextBlockExtractor::assertBlockEditable($document, $blockId, $protection);
        [$path, $block] = TextReplacement::find($document, $blockId);
        if (TextReplacement::identity($block) !== ($conditions['block_identity'] ?? null)) {
            throw OfficeException::preconditionFailed('target_changed');
        }
        $target = TextReplacement::target($block, $expected);
        $applied = TextReplacement::apply($document, $path, $block, $target, $expected, $replacement);
        if ($applied['evidence']['start_utf16'] !== ($conditions['start_utf16'] ?? null)
            || TextReplacement::length($expected) !== ($conditions['length_utf16'] ?? null)) {
            throw OfficeException::preconditionFailed('target_changed');
        }

        $applied['evidence']['block_id'] = $blockId;

        return $applied;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $conditions
     * @return array{document: array<string, mixed>, evidence: array<string, mixed>}
     */
    private function applyInsertBlock(array $document, array $conditions, ContentProtectionPolicy $protection): array
    {
        $anchorBlockId = $conditions['anchor_block_id'] ?? null;
        $anchorIdentity = $conditions['anchor_identity'] ?? null;
        $position = $conditions['position'] ?? null;
        $newBlockId = $conditions['new_block_id'] ?? null;
        $blockType = $conditions['block_type'] ?? null;
        $text = $conditions['text'] ?? null;
        $level = $conditions['level'] ?? null;
        $rawMarks = $conditions['marks'] ?? [];

        if (! is_string($anchorBlockId) || $anchorBlockId === ''
            || ! is_string($anchorIdentity) || $anchorIdentity === ''
            || ! is_string($position) || ! in_array($position, ['before', 'after'], true)
            || ! is_string($newBlockId) || $newBlockId === ''
            || ! is_string($blockType) || ! in_array($blockType, ['paragraph', 'heading'], true)
            || ! is_string($text)
            || ($level !== null && ! is_int($level))
            || ! is_array($rawMarks)) {
            throw OfficeException::preconditionFailed();
        }

        if (in_array($newBlockId, TextReplacement::extractBlockIds($document), true)) {
            throw OfficeException::preconditionFailed('block_id_exists');
        }

        $marks = array_values(array_filter($rawMarks, is_string(...)));
        $newBlock = TextReplacement::buildBlock($newBlockId, $blockType, $text, $level, $marks);

        if (! $protection->isEmpty()) {
            $found = RichTextBlockExtractor::findBlockWithAncestors($document, $anchorBlockId);
            if ($found !== null) {
                if ($protection->modeForPath([...$found['ancestors'], $found['rawBlock']]) === 'hidden') {
                    throw OfficeException::resourceUnavailable();
                }
                if ($protection->modeForPath($found['ancestors']) === 'read_only') {
                    throw OfficeException::unsupportedContent('content_protected');
                }
                $newMode = $protection->modeForPath([...$found['ancestors'], $newBlock]);
                if ($newMode === 'hidden') {
                    throw OfficeException::resourceUnavailable();
                }
                if ($newMode === 'read_only') {
                    throw OfficeException::unsupportedContent('content_protected');
                }
            }
        }

        [$anchorPath, $anchorBlock] = TextReplacement::find($document, $anchorBlockId);
        if (TextReplacement::identity($anchorBlock) !== $anchorIdentity) {
            throw OfficeException::preconditionFailed('target_changed');
        }

        $markObjects = $text === ''
            ? []
            : array_map(static fn (string $mark): array => ['type' => $mark], $marks);

        return [
            'document' => TextReplacement::insertRelative($document, $anchorPath, $position, $newBlock),
            'evidence' => [
                'operation' => 'insert_block',
                'block_id' => $newBlockId,
                'anchor_block_id' => $anchorBlockId,
                'position' => $position,
                'start_utf16' => 0,
                'length_utf16' => TextReplacement::length($text),
                'replacement' => $text,
                'marks' => $markObjects,
                'committed_text' => $text,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $conditions
     * @return array{document: array<string, mixed>, evidence: array<string, mixed>}
     */
    private function applyDeleteBlock(array $document, array $conditions, ContentProtectionPolicy $protection): array
    {
        $blockId = $conditions['block_id'] ?? null;
        $blockIdentity = $conditions['block_identity'] ?? null;
        if (! is_string($blockId) || $blockId === '' || ! is_string($blockIdentity) || $blockIdentity === '') {
            throw OfficeException::preconditionFailed();
        }

        RichTextBlockExtractor::assertBlockEditable($document, $blockId, $protection);
        [$path, $block] = TextReplacement::find($document, $blockId);
        if (TextReplacement::identity($block) !== $blockIdentity) {
            throw OfficeException::preconditionFailed('target_changed');
        }

        return [
            'document' => TextReplacement::deleteAt($document, $path),
            'evidence' => [
                'operation' => 'delete_block',
                'block_id' => $blockId,
                'deleted_block_absent' => true,
                'start_utf16' => 0,
                'length_utf16' => 0,
                'replacement' => '',
                'marks' => [],
                'committed_text' => '',
            ],
        ];
    }

    public function lookup(BoundOwnerRoute $route): ?OwnerCommandState
    {
        return $this->commands->lookup($route);
    }

    public function status(CommandScope $scope): CommandOutcome
    {
        $this->access->resource($scope->context, $scope->resourceId);

        return $this->commands->findOutcome($scope) ?? new CommandOutcome($scope->commandId, 'running');
    }

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
    {
        return $this->verifier->verify($context, $resourceId, $receiptId, $mode);
    }

    public function expectedTextChecks(CallContext $context, string $resourceId, string $receiptId, Marker $marker): array
    {
        return $this->verifier->expectedTextChecks($context, $resourceId, $receiptId, $marker);
    }
}

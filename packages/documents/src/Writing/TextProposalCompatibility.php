<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Writing;

use Vaulter\Ai\Core\Contracts\ProposalTargetCompatibility;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Contracts\LiveTextJournal;
use Vaulter\Ai\Documents\Host\TextDocumentAccess;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;

final readonly class TextProposalCompatibility implements ProposalTargetCompatibility
{
    public function __construct(
        private ResourceDirectory $directory,
        private TextDocumentAccess $access,
        private DocumentsManager $documents,
        private OfficeRegistry $registry,
        private ?RunAuthority $authority = null,
    ) {}

    public function incompatibility(CallContext $initiator, StoredProposal $proposal): ?ErrorCode
    {
        $plan = $proposal->plan;
        $citation = $plan->preconditions['citation'] ?? null;
        $estimate = $plan->command === AddComment::COMMAND && is_array($citation) && isset($citation['comparison']);
        if ((! $estimate && $plan->command !== ReplaceExact::COMMAND) || ! $proposal->hasPayload) {
            return null;
        }
        $resource = $this->directory->findAccessible($initiator, $plan->resourceId, $estimate ? 'comment' : 'edit');
        if ($resource === null) {
            return ErrorCode::ResourceUnavailable;
        }
        $conditions = $plan->preconditions;

        try {
            if ($estimate && $this->authority?->citationCurrent($initiator, $citation) !== true) {
                return ErrorCode::ScopeChanged;
            }
            $document = $this->documents->in($this->access->drive($initiator, $resource));
            $meta = $document->metadata($resource->resourceId);
            if ($meta->generation !== $plan->base->generation || $meta->documentId !== ($conditions['document_id'] ?? null)
                || $meta->writeMode !== ($conditions['write_mode'] ?? null)) {
                return ErrorCode::GenerationChanged;
            }
            if ($meta->type !== ($conditions['type'] ?? null) || $meta->schemaVersion !== ($conditions['schema'] ?? null)) {
                return ErrorCode::SchemaChanged;
            }
            $owner = $this->registry->ownerFor($plan->command, $meta->writeMode);
            if ($owner === null || $owner->key() !== $plan->ownerKey) {
                return ErrorCode::UnsupportedContent;
            }
            $snapshot = $this->access->content($initiator, $resource);
            $position = match (true) {
                $estimate => $this->access->commentMarker($initiator, $resource, $meta)->position,
                $owner instanceof LiveTextJournal => $owner->projected($initiator, $resource, $snapshot->epoch, $snapshot->stateVersion)?->position,
                default => $snapshot->stateVersion,
            };
            if ($position === null || $position < $plan->base->position) {
                return ErrorCode::ProjectionPending;
            }
            if ($snapshot->epoch !== $meta->generation || $snapshot->type !== $meta->type || $snapshot->schemaVersion !== $meta->schemaVersion) {
                return ErrorCode::GenerationChanged;
            }
            $blockId = $conditions['block_id'] ?? null;
            if (! $snapshot->content instanceof TipTapContent || ! is_string($blockId)) {
                return ErrorCode::UnsupportedContent;
            }
            $body = $snapshot->content->toArray();
            $protection = ContentProtectionPolicy::resolve($initiator, $resource);
            if ($estimate) {
                $found = RichTextBlockExtractor::findBlockWithAncestors($body, $blockId);
                if ($found === null || $protection->modeForPath([...$found['ancestors'], $found['rawBlock']]) === 'hidden') {
                    return ErrorCode::PreconditionFailed;
                }
            } else {
                RichTextBlockExtractor::assertBlockEditable($body, $blockId, $protection);
            }
            [, $block] = TextReplacement::find($body, $blockId);

            return TextReplacement::identity($block) === ($conditions['block_identity'] ?? null)
                ? null : ErrorCode::PreconditionFailed;
        } catch (OfficeException $failure) {
            return $failure->errorCode;
        } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException) {
            return ErrorCode::ResourceUnavailable;
        }
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Writing;

use Illuminate\Contracts\Container\Container;
use Vaulter\Ai\Core\Contracts\ProposalTargetVisibility;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Host\TextDocumentAccess;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;

final readonly class TextProposalVisibility implements ProposalTargetVisibility
{
    public function __construct(private TextDocumentAccess $access, private Container $container) {}

    public function canView(CallContext $viewer, ResourceEntry $resource, StoredProposal $proposal): bool
    {
        $plan = $proposal->plan;
        if ($plan->command !== ReplaceExact::COMMAND) {
            return true;
        }
        if (! $proposal->hasPayload) {
            return false;
        }

        $blockId = $plan->preconditions['block_id'] ?? null;
        $documentId = $plan->preconditions['document_id'] ?? null;
        if (! is_string($blockId) || $blockId === '' || ! is_string($documentId) || $documentId === '') {
            return false;
        }

        try {
            if ($this->container->bound(ProposalVisibilityPolicy::class)) {
                $context = $this->access->drive($viewer, $resource)->extension(DriveDocumentMutation::class)->context();
                if (! $this->container->make(ProposalVisibilityPolicy::class)->canRead($context, $documentId, $plan->proposalId, $blockId)) {
                    return false;
                }
            }

            $protection = ContentProtectionPolicy::resolve($viewer, $resource);
            if ($protection->hiddenTypes === [] && $protection->hiddenAttributes === []) {
                return true;
            }

            $snapshot = $this->access->content($viewer, $resource);
            if (! $snapshot->content instanceof TipTapContent || $snapshot->documentId !== $documentId) {
                return false;
            }
            $target = RichTextBlockExtractor::findBlockWithAncestors($snapshot->content->toArray(), $blockId);

            return $target !== null && $protection->canReadPath([...$target['ancestors'], $target['rawBlock']]);
        } catch (OfficeException) {
            return false;
        }
    }
}

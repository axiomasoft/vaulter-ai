<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Host;

use Vaulter\Ai\Core\Contracts\PublishedRevisionPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Persistence\PublicationProfiles;
use Vaulter\Ai\Documents\Projection\ExtractedTextBlock;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Ai\Documents\Projection\TextProjectionReader;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\Data\Snapshots\DocumentSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\DocumentContentDegradedException;
use Vaulter\Documents\Exceptions\DocumentRevisionNotFoundException;
use Vaulter\Documents\Exceptions\DocumentStatePendingException;
use Vaulter\Documents\Exceptions\DocumentTypeUnavailableException;
use Vaulter\Documents\Exceptions\NotADocumentException;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;

/** Resolve only immutable, audience-approved copies through the actor's Documents egress gate. */
final readonly class PublishedText
{
    private const string PREFIX = 'published.';

    public function __construct(
        private PublicationProfiles $profiles,
        private DocumentsManager $documents,
        private RichTextBlockExtractor $extractor,
        private TextProjectionReader $projection,
    ) {}

    public function policy(CallContext $context): ?PublishedRevisionPolicy
    {
        return $this->profiles->policy($context->profile);
    }

    /**
     * A raw ID addresses the current release. Search and citations return a pinned ID,
     * so withdrawing or replacing a release invalidates frozen results and read tokens.
     *
     * @return array{ResourceEntry,DocumentSnapshot}|null
     */
    public function resolve(PublishedRevisionPolicy $policy, CallContext $context, DriveHandle $acting, string $id, ?string $query = null): ?array
    {
        $pinned = str_starts_with($id, self::PREFIX);
        $nodeId = $pinned ? (explode('.', $id, 3)[1] ?? '') : $id;
        $driveId = $acting->snapshot()->id;
        if ($context->driveId !== null && $context->driveId !== '' && $context->driveId !== $driveId) {
            return null;
        }
        $copy = $policy->publication($context, $driveId, $nodeId);
        if ($copy === null || $nodeId === '' || $copy->nodeId !== $nodeId || $copy->revisionId === '' || $copy->title === '') {
            return null;
        }
        $releaseId = self::PREFIX.$nodeId.'.'.hash('sha256', json_encode([
            $context->tenantId, $context->projectScope, $context->profile, $context->policyRevision,
            $driveId, $nodeId, $copy->revisionId, $copy->title,
        ], JSON_THROW_ON_ERROR));
        if (($pinned && ! hash_equals($releaseId, $id)) || strlen($releaseId) > 255) {
            return null;
        }

        try {
            $snapshot = $this->documents->in($acting)->content($nodeId, $copy->revisionId);
        } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException|NotADocumentException|DocumentRevisionNotFoundException|DocumentTypeUnavailableException|DocumentContentDegradedException|DocumentStatePendingException) {
            return null;
        }
        if ($snapshot->type !== 'vaulter/rich-text' || ! $snapshot->content instanceof TipTapContent
            || $snapshot->nodeId !== $nodeId || $snapshot->revision?->id !== $copy->revisionId) {
            return null;
        }
        $entry = new ResourceEntry(
            resourceId: $releaseId,
            resourceType: ResourceType::Text,
            title: $copy->title,
            writeMode: 'read_only',
            schemaRevision: (string) $snapshot->schemaVersion,
            driveId: $driveId,
            metadata: ['publication_state' => 'published', 'node_id' => $nodeId, 'revision_id' => $copy->revisionId],
        );
        if (! $policy->allows($context, $entry, 'published')) {
            return null;
        }
        $query = trim($query ?? '');
        if ($query !== '') {
            $matches = $this->projection->publishedMatches($this->blocks($context, $snapshot), $query);
            if ($matches === [] && mb_stripos($copy->title, $query) === false) {
                return null;
            }
            $entry = new ResourceEntry(
                $releaseId, ResourceType::Text, $copy->title, 'read_only', $entry->schemaRevision, $driveId,
                metadata: $entry->metadata + ['search_matches' => $matches],
            );
        }

        return [$entry, $snapshot];
    }

    /** @return list<ExtractedTextBlock> */
    public function blocks(CallContext $context, DocumentSnapshot $snapshot): array
    {
        $protection = ContentProtectionPolicy::resolve($context);
        $document = $snapshot->content->toArray();

        return $this->extractor->extract($protection->isEmpty() ? $document : self::visibleTree($document, $protection));
    }

    /**
     * Remove hidden headings before computing paths, search text or ordinals.
     *
     * @param  array<string,mixed>  $node
     * @return array<string,mixed>
     */
    private static function visibleTree(array $node, ContentProtectionPolicy $policy): array
    {
        if (! $policy->canReadNode($node)) {
            return [];
        }
        if (is_array($node['content'] ?? null)) {
            $visible = [];
            foreach ($node['content'] as $child) {
                if (is_array($child)) {
                    $filtered = self::visibleTree(array_filter($child, 'is_string', ARRAY_FILTER_USE_KEY), $policy);
                    if ($filtered !== []) {
                        $visible[] = $filtered;
                    }
                }
            }
            $node['content'] = $visible;
        }

        return $node;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Host;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Ai\Core\Contracts\PublishedEditionPolicy;
use Vaulter\Ai\Core\Contracts\PublishedRevisionPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Persistence\PublicationProfiles;
use Vaulter\Ai\Documents\Projection\ExtractedTextBlock;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Ai\Documents\Projection\TextProjectionReader;
use Vaulter\Documents\Content\TipTap\TipTapContent;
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

/** Resolve only immutable, audience-approved copies through the selected owner's egress gate. */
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
     * @return array{ResourceEntry,array<string,mixed>,Marker}|null
     */
    public function resolve(PublishedRevisionPolicy $policy, CallContext $context, DriveHandle $drive, string $id, ?string $query = null): ?array
    {
        $pinned = preg_match('/\Apublished\.(.+)\.[0-9a-f]{64}\z/', $id, $match) === 1;
        $nodeId = $pinned ? $match[1] : $id;
        $actor = $context->actor;
        if (! $actor instanceof Authorizable) {
            return null;
        }
        $driveId = $drive->snapshot()->id;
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

        if ($policy instanceof PublishedEditionPolicy) {
            // The public ID names one immutable release. Never fall through to a raw node.
            $edition = $policy->readEdition($context, $driveId, $copy);
            if ($edition === null || $edition['id'] !== $nodeId || ($edition['content']['type'] ?? null) !== 'doc') {
                return null;
            }
            $content = $edition['content'];
            $marker = new Marker(1, 1);
            $schema = '1';
        } else {
            try {
                $snapshot = $this->documents->in($drive->actingAs($actor))->content($nodeId, $copy->revisionId);
            } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException|NotADocumentException|DocumentRevisionNotFoundException|DocumentTypeUnavailableException|DocumentContentDegradedException|DocumentStatePendingException) {
                return null;
            }
            if ($snapshot->type !== 'vaulter/rich-text' || ! $snapshot->content instanceof TipTapContent
                || $snapshot->nodeId !== $nodeId || $snapshot->revision?->id !== $copy->revisionId) {
                return null;
            }
            $content = $snapshot->content->toArray();
            $marker = new Marker($snapshot->revision->epoch, $snapshot->revision->stateVersion);
            $schema = (string) $snapshot->schemaVersion;
        }
        $entry = new ResourceEntry(
            resourceId: $releaseId,
            resourceType: ResourceType::Text,
            title: $copy->title,
            writeMode: 'read_only',
            schemaRevision: $schema,
            driveId: $driveId,
            metadata: ['publication_state' => 'published', 'node_id' => $nodeId, 'revision_id' => $copy->revisionId],
        );
        if (! $policy->allows($context, $entry, 'published')) {
            return null;
        }
        $query = trim($query ?? '');
        if ($query !== '') {
            $matches = $this->projection->publishedMatches($this->blocks($context, $content), $query);
            if ($matches === [] && mb_stripos($copy->title, $query) === false) {
                return null;
            }
            $entry = new ResourceEntry(
                $releaseId, ResourceType::Text, $copy->title, 'read_only', $entry->schemaRevision, $driveId,
                metadata: $entry->metadata + ['search_matches' => $matches],
            );
        }

        return [$entry, $content, $marker];
    }

    /**
     * @param  array<string,mixed>  $document
     * @return list<ExtractedTextBlock>
     */
    public function blocks(CallContext $context, array $document): array
    {
        $protection = ContentProtectionPolicy::resolve($context);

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

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Host;

use Generator;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Throwable;
use Vaulter\Ai\Core\Contracts\PublicationDirectory;
use Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Documents\Contracts\DocumentScopeResolver;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Ai\Documents\Projection\TextProjectionReader;
use Vaulter\Ai\Drive\DriveResourceResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\SearchOptions;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Vaulter;
use Vaulter\Support\Identity;

/**
 * Resolves authorized Vaulter Drive document resources for AI SDK search, read, and describe operations
 * strictly through Vaulter's public #[Api] boundary (ADR-0030 compliant).
 *
 * @phpstan-import-type SearchHit from TextProjectionReader
 */
final readonly class VaulterResourceDirectory implements PublicationDirectory
{
    public function __construct(
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private DocumentScopeResolver $scopes,
        private TextProjectionReader $projection,
        private VaulterDatabase $vaulterDb,
        private ?PublicationVisibilityPolicy $publicationVisibility = null,
        private ?PublishedText $published = null,
    ) {}

    public function supportsPublishedCopies(): bool
    {
        return $this->published !== null;
    }

    /**
     * @return list<ResourceEntry>
     */
    public function searchCandidates(
        CallContext $context,
        string $query,
        ?ResourceType $resourceType,
        int $maxCandidates,
    ): array {
        $actor = $context->actor;
        if (! $actor instanceof Authorizable || $maxCandidates < 1) {
            return [];
        }

        /** @var array<string, ResourceEntry> $found */
        $found = [];
        $policy = $this->published?->policy($context);
        if ($policy !== null) {
            if ($resourceType !== null && $resourceType !== ResourceType::Text) {
                return [];
            }
            foreach ($this->driveResolver()->candidateDrives($context, $actor) as $drive) {
                foreach ($policy->publicationCandidates($context, $drive->snapshot()->id, $query) as $nodeId) {
                    $copy = $this->published->resolve($policy, $context, $drive, $nodeId, $query);
                    if ($copy !== null) {
                        $found[$copy[0]->resourceId] = $copy[0];
                        if (count($found) >= $maxCandidates) {
                            break 2;
                        }
                    }
                }
            }

            return array_values($found);
        }
        $trimmed = trim($query);
        $searchText = $resourceType === null || $resourceType === ResourceType::Text;
        $unicodeTitles = $this->vaulterDb->driver() !== 'pgsql' && preg_match('/[^\x00-\x7F]/', $trimmed) === 1;
        $batches = $this->searchBatches($context, $actor, $searchText ? $trimmed : '', min(200, max(8, $maxCandidates)));

        foreach ($batches as [$acting, $scope, $firstPage, $provenanceByNode, $legacyByDoc]) {
            if ($firstPage) {
                $this->collectTitleMatches($acting, $context, $scope, $query, $resourceType, $maxCandidates, $provenanceByNode, $found);
                if (count($found) >= $maxCandidates) {
                    return array_values($found);
                }
            }

            // A title from an earlier page may still need its body citations.
            $pendingNodeIds = [];
            foreach ($provenanceByNode as $nodeId => $hit) {
                if (! isset($found[$nodeId]->metadata['search_matches'])) {
                    $pendingNodeIds[$nodeId] = $hit;
                }
            }

            $needsUnicodeFallback = $firstPage && $unicodeTitles;

            if ($pendingNodeIds !== [] && count($pendingNodeIds) <= 8 && ! $needsUnicodeFallback) {
                foreach ($pendingNodeIds as $nodeId => $hit) {
                    $node = DriveResourceResolver::findAuthorizedNode($acting, strval($nodeId));
                    if ($node === null || ! self::currentHit($node, $hit)) {
                        continue;
                    }
                    $entry = $this->toEntry($node);
                    if ($entry === null || ($resourceType !== null && $entry->resourceType !== $resourceType)) {
                        continue;
                    }
                    $enriched = $this->withEntryMetadata($acting, $context, $query, $entry, $hit['publication_state'], $hit);
                    if ($enriched === null || ! $this->allowsPublication($context, $enriched, $hit['publication_state'])) {
                        continue;
                    }
                    $found[$enriched->resourceId] = $enriched;
                    if (count($found) >= $maxCandidates) {
                        return array_values($found);
                    }
                }
            } elseif ($pendingNodeIds !== [] || $needsUnicodeFallback) {
                $this->collectFromDriveScan(
                    acting: $acting,
                    context: $context,
                    scope: $scope,
                    query: $query,
                    queryLower: $needsUnicodeFallback ? mb_strtolower($trimmed) : null,
                    resourceType: $resourceType,
                    maxCandidates: $maxCandidates,
                    provenanceByNode: $provenanceByNode,
                    found: $found,
                );
                if (count($found) >= $maxCandidates) {
                    return array_values($found);
                }
            }

            // Rare pre-migration projection heads without node_id only.
            if ($legacyByDoc !== []) {
                $this->collectLegacyDocMatches($acting, $context, $query, $resourceType, $maxCandidates, $legacyByDoc, $found);
                if (count($found) >= $maxCandidates) {
                    return array_values($found);
                }
            }
        }

        return array_values($found);
    }

    /**
     * Share each projection page across all drives in its scope before advancing past denied hits.
     *
     * @return Generator<int, array{DriveHandle, array{tenant_id: int|string, project_scope: string}, bool, array<string, SearchHit>, array<string, SearchHit>}>
     */
    private function searchBatches(CallContext $context, Authorizable $actor, string $query, int $limit): Generator
    {
        $groups = [];
        foreach ($this->driveResolver()->candidateDrives($context, $actor) as $drive) {
            $scope = $this->scopes->forContext($context, $drive->snapshot()->id);
            $key = serialize([(string) $scope['tenant_id'], $scope['project_scope']]);
            $groups[$key]['scope'] = $scope;
            $groups[$key]['drives'][] = $drive->actingAs($actor);
        }

        $protection = ContentProtectionPolicy::resolve($context, null);
        foreach ($groups as ['scope' => $scope, 'drives' => $drives]) {
            $after = null;
            do {
                $hits = $query === '' ? [] : $this->projection->searchMatchingProvenance(
                    tenantKey: $scope['tenant_id'],
                    projectScope: $scope['project_scope'],
                    query: $query,
                    limit: $limit,
                    includeMatches: $protection->hiddenTypes === [] && $protection->hiddenAttributes === [],
                    afterDocumentId: $after,
                );
                $provenanceByNode = [];
                $legacyByDoc = [];
                foreach ($hits as $hit) {
                    if ($hit['node_id'] !== null) {
                        $provenanceByNode[(string) $hit['node_id']] = $hit;
                    } else {
                        $legacyByDoc[(string) $hit['document_id']] = $hit;
                    }
                }
                foreach ($drives as $acting) {
                    yield [$acting, $scope, $after === null, $provenanceByNode, $legacyByDoc];
                }
                $after = array_last($hits)['document_id'] ?? null;
            } while (count($hits) === $limit);
        }
    }

    public function findAccessible(
        CallContext $context,
        string $resourceId,
        string $permission = 'view',
    ): ?ResourceEntry {
        $actor = $context->actor;
        if (! $actor instanceof Authorizable) {
            return null;
        }

        if ($this->published?->policy($context) !== null) {
            return $permission === Ability::View->value
                ? ($this->filterPublished($context, [$resourceId], '')[$resourceId] ?? null)
                : null;
        }

        return $this->driveResolver()->findAccessible($context, $actor, $resourceId, $permission);
    }

    /**
     * @param  list<string>  $resourceIds
     * @return array<string, ResourceEntry>
     */
    public function filterAccessible(
        CallContext $context,
        array $resourceIds,
        string $permission = 'view',
    ): array {
        $actor = $context->actor;
        if (! $actor instanceof Authorizable || $resourceIds === []) {
            return [];
        }

        if ($this->published?->policy($context) !== null) {
            return $permission === Ability::View->value ? $this->filterPublished($context, $resourceIds, '') : [];
        }

        return $this->driveResolver()->filterAccessible($context, $actor, $resourceIds, $permission);
    }

    /** @param list<string> $resourceIds */
    public function filterPublished(CallContext $context, array $resourceIds, string $query): array
    {
        $actor = $context->actor;
        $policy = $this->published?->policy($context);
        if (! $actor instanceof Authorizable || $policy === null) {
            return [];
        }
        $entries = [];
        foreach ($this->driveResolver()->candidateDrives($context, $actor) as $drive) {
            foreach ($resourceIds as $resourceId) {
                $copy = $this->published->resolve($policy, $context, $drive, $resourceId, $query);
                if ($copy !== null) {
                    $entries[$resourceId] = $copy[0];
                }
            }
        }

        return $entries;
    }

    /**
     * @param  array{tenant_id: int|string, project_scope: string}  $scope
     * @param  array<string, SearchHit>  $provenanceByNode
     * @param  array<string, ResourceEntry>  $found
     */
    private function collectTitleMatches(
        DriveHandle $acting,
        CallContext $context,
        array $scope,
        string $query,
        ?ResourceType $resourceType,
        int $maxCandidates,
        array $provenanceByNode,
        array &$found,
    ): void {
        $cursor = null;
        do {
            try {
                $page = $acting->nodes()->search(
                    $query,
                    SearchOptions::make()->perPage(min(200, max(20, $maxCandidates)))->cursor($cursor),
                );
            } catch (Throwable) {
                break;
            }

            $pageEntries = [];
            foreach ($page->items as $node) {
                /** @var NodeSnapshot $node */
                if (isset($provenanceByNode[$node->id]) && ! self::currentHit($node, $provenanceByNode[$node->id])) {
                    continue;
                }
                $entry = $this->toEntry($node);
                if ($entry !== null && ($resourceType === null || $entry->resourceType === $resourceType)) {
                    $pageEntries[] = $entry;
                }
            }

            $this->appendFilteredEntries($acting, $context, $query, $scope, $pageEntries, $provenanceByNode, $maxCandidates, $found);
            if (count($found) >= $maxCandidates) {
                return;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
    }

    /**
     * @param  array{tenant_id: int|string, project_scope: string}  $scope
     * @param  array<string, SearchHit>  $provenanceByNode
     * @param  array<string, ResourceEntry>  $found
     */
    private function collectFromDriveScan(
        DriveHandle $acting,
        CallContext $context,
        array $scope,
        string $query,
        ?string $queryLower,
        ?ResourceType $resourceType,
        int $maxCandidates,
        array $provenanceByNode,
        array &$found,
    ): void {
        $cursor = null;
        do {
            try {
                $page = $acting->nodes()->search(
                    '',
                    SearchOptions::make()->perPage(min(200, max(50, $maxCandidates)))->cursor($cursor),
                );
            } catch (Throwable) {
                break;
            }

            $candidates = [];
            foreach ($page->items as $node) {
                /** @var NodeSnapshot $node */
                $entry = $this->toEntry($node);
                if ($entry === null || ($resourceType !== null && $entry->resourceType !== $resourceType)) {
                    continue;
                }
                $isProvenanceHit = isset($provenanceByNode[$entry->resourceId]);
                if ($isProvenanceHit && ! self::currentHit($node, $provenanceByNode[$entry->resourceId])) {
                    continue;
                }
                $isTitleHit = $queryLower !== null && str_contains(mb_strtolower($entry->title), $queryLower);
                if ($isProvenanceHit || $isTitleHit) {
                    $candidates[] = $entry;
                }
            }

            $this->appendFilteredEntries($acting, $context, $query, $scope, $candidates, $provenanceByNode, $maxCandidates, $found);
            if (count($found) >= $maxCandidates) {
                return;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
    }

    /**
     * @param  list<ResourceEntry>  $entries
     * @param  array{tenant_id: int|string, project_scope: string}  $scope
     * @param  array<string, SearchHit>  $provenanceByNode
     * @param  array<string, ResourceEntry>  $found
     */
    private function appendFilteredEntries(
        DriveHandle $acting,
        CallContext $context,
        string $query,
        array $scope,
        array $entries,
        array $provenanceByNode,
        int $maxCandidates,
        array &$found,
    ): void {
        if ($entries === []) {
            return;
        }

        $missingTextIds = [];
        foreach ($entries as $entry) {
            if ($entry->resourceType === ResourceType::Text && ! isset($provenanceByNode[$entry->resourceId])) {
                $missingTextIds[] = $entry->resourceId;
            }
        }

        $heads = $missingTextIds !== []
            ? $this->projection->headsByNodeIds($scope['tenant_id'], $scope['project_scope'], $missingTextIds)
            : [];

        foreach ($entries as $entry) {
            $prov = $provenanceByNode[$entry->resourceId] ?? null;
            $pubState = $prov['publication_state']
                ?? $heads[$entry->resourceId]['publication_state']
                ?? ($entry->resourceType === ResourceType::Text ? 'unknown' : 'published');

            $enriched = $this->withEntryMetadata($acting, $context, $query, $entry, $entry->resourceType === ResourceType::Text ? $pubState : null, $prov);
            if ($enriched === null || ! $this->allowsPublication($context, $enriched, $pubState)) {
                continue;
            }

            $existing = $found[$enriched->resourceId] ?? null;
            if ($existing !== null && ! isset($existing->metadata['search_matches']) && isset($enriched->metadata['search_matches'])) {
                $found[$enriched->resourceId] = $enriched;
            } elseif ($existing === null) {
                $found[$enriched->resourceId] = $enriched;
                if (count($found) >= $maxCandidates) {
                    return;
                }
            }
        }
    }

    /**
     * @param  array<string, SearchHit>  $legacyByDoc
     * @param  array<string, ResourceEntry>  $found
     */
    private function collectLegacyDocMatches(
        DriveHandle $acting,
        CallContext $context,
        string $query,
        ?ResourceType $resourceType,
        int $maxCandidates,
        array $legacyByDoc,
        array &$found,
    ): void {
        $remaining = $legacyByDoc;
        foreach (DriveResourceResolver::visibleDocuments($acting) as $node) {
            $entry = $this->toEntry($node);
            if ($entry === null || $entry->resourceType !== ResourceType::Text || ($resourceType !== null && $resourceType !== ResourceType::Text)) {
                continue;
            }
            try {
                $metadata = $this->documents->in($acting)->metadata($node->id);
            } catch (Throwable) {
                continue;
            }
            $docKey = (string) (Identity::key($metadata->documentId) ?? '');
            if ($docKey !== '' && isset($remaining[$docKey])) {
                $hit = $remaining[$docKey];
                unset($remaining[$docKey]);
                if (! self::currentHit($node, $hit)) {
                    continue;
                }
                $enriched = $this->withEntryMetadata($acting, $context, $query, $entry, $hit['publication_state'], $hit);
                if ($enriched !== null && $this->allowsPublication($context, $enriched, $hit['publication_state'])) {
                    $found[$enriched->resourceId] = $enriched;
                    if (count($found) >= $maxCandidates) {
                        return;
                    }
                }
            }
            if ($remaining === []) {
                return;
            }
        }
    }

    /** @param array{generation:int,position:int} $hit */
    private static function currentHit(NodeSnapshot $node, array $hit): bool
    {
        return $node->document !== null && $node->document->epoch === $hit['generation']
            && $node->document->stateVersion === $hit['position'];
    }

    private function allowsPublication(CallContext $context, ResourceEntry $entry, string $publicationState): bool
    {
        if ($this->publicationVisibility === null) {
            return true;
        }

        return $this->publicationVisibility->allows($context, $entry, $publicationState);
    }

    /**
     * @param  array{generation:int,position:int,matches:list<array<string,mixed>>}|null  $hit
     */
    private function withEntryMetadata(
        DriveHandle $acting,
        CallContext $context,
        string $query,
        ResourceEntry $entry,
        ?string $publicationState,
        ?array $hit,
    ): ?ResourceEntry {
        $matches = $hit['matches'] ?? [];
        if ($hit !== null) {
            $policy = ContentProtectionPolicy::resolve($context, $entry);
            if ($policy->hiddenTypes !== [] || $policy->hiddenAttributes !== []) {
                // Recheck the authorized snapshot before the citation cap, including ancestor rules.
                try {
                    $snapshot = $this->documents->in($acting)->content($entry->resourceId);
                } catch (Throwable) {
                    return null;
                }
                if ($snapshot->epoch !== $hit['generation'] || $snapshot->stateVersion !== $hit['position']) {
                    return null;
                }
                $blocks = (new RichTextBlockExtractor)->extract($snapshot->content->toArray(), $policy);
                $matches = $this->projection->publishedMatches($blocks, $query);
                if ($matches === [] && mb_stripos($entry->title, trim($query)) === false) {
                    return null;
                }
            }
        }

        if ($publicationState === null && $matches === []) {
            return $entry;
        }

        $metadata = $entry->metadata;
        if ($publicationState !== null) {
            $metadata['publication_state'] = $publicationState;
        }
        if ($matches !== []) {
            $metadata['search_matches'] = $matches;
        }

        return new ResourceEntry(
            resourceId: $entry->resourceId,
            resourceType: $entry->resourceType,
            title: $entry->title,
            writeMode: $entry->writeMode,
            schemaRevision: $entry->schemaRevision,
            driveId: $entry->driveId,
            sortKey: $entry->sortKey,
            metadata: $metadata,
        );
    }

    private function driveResolver(): DriveResourceResolver
    {
        return new DriveResourceResolver(
            $this->vaulter,
            $this->matchesScope(...),
            $this->toEntry(...),
            scanLargeViewBatches: true,
        );
    }

    private function matchesScope(CallContext $context, DriveHandle $drive): bool
    {
        $snapshot = $drive->snapshot();
        $driveScope = $this->scopes->forDriveEvent($snapshot->tenantId, $snapshot->id);
        $callerScope = $this->scopes->forContext($context, $snapshot->id);

        return (string) $driveScope['tenant_id'] === (string) $callerScope['tenant_id']
            && $driveScope['project_scope'] === $callerScope['project_scope'];
    }

    private function toEntry(NodeSnapshot $node): ?ResourceEntry
    {
        if ($node->kind !== NodeKind::Document || $node->document === null || $node->trashedAt !== null) {
            return null;
        }

        $type = match ($node->document->type) {
            'vaulter/rich-text' => ResourceType::Text,
            'vaulter/spreadsheet' => ResourceType::Sheet,
            'vaulter/pdf' => ResourceType::Pdf,
            'vaulter/html' => ResourceType::Html,
            default => null,
        };
        if ($type === null) {
            return null;
        }

        return new ResourceEntry(
            resourceId: $node->id,
            resourceType: $type,
            title: $node->name,
            writeMode: in_array($type, [ResourceType::Pdf, ResourceType::Html], true) ? 'read_only' : null,
            schemaRevision: (string) $node->document->schemaVersion,
            driveId: $node->driveId,
        );
    }
}

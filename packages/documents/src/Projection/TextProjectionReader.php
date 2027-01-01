<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Projection;

use Generator;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use JsonException;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Core\Persistence\QueryRecord;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;

/**
 * Snapshot-consistent reader of published AI text projections using single-query JOINs
 * against v_ai_text_projection_heads and v_ai_text_blocks.
 *
 * @phpstan-type SearchHit array{
 *   document_id: string|int,
 *   node_id: string|int|null,
 *   revision_id: string|int|null,
 *   generation: int,
 *   position: int,
 *   publication_state: string,
 *   matches: list<array{kind: 'document_block', block_id: string, snippet: string, ordinal: int, path?: list<string>}>
 * }
 */
final readonly class TextProjectionReader
{
    private const string PG_MATCH = "to_tsvector('simple'::regconfig, b.search_text) @@ plainto_tsquery('simple'::regconfig, ?)";

    public function __construct(
        private VaulterDatabase $database,
        private DatabaseOptions $vaulterDbOptions,
        private PayloadCipher $cipher,
        private Clock $clock,
        private ConfigRepository $config,
    ) {}

    /**
     * @return array{generation: int, position: int, build_id: string, projector_version: int, node_id: string|int|null, revision_id: string|int|null, publication_state: string}|null
     */
    public function head(int|string $tenantKey, string $projectScope, string|int $documentId): ?array
    {
        $row = $this->database->connection()
            ->table($this->vaulterDbOptions->table('ai_text_projection_heads'))
            ->where('tenant_id', $tenantKey)
            ->where('project_scope', $projectScope)
            ->where('document_id', $documentId)
            ->first([
                'source_generation',
                'source_position',
                'build_id',
                'projector_version',
                'node_id',
                'revision_id',
                'publication_state',
            ]);

        return $row === null ? null : $this->normalizeHeadRow($row);
    }

    /**
     * @return array{generation: int, position: int, build_id: string, projector_version: int, node_id: string|int|null, revision_id: string|int|null, publication_state: string}|null
     */
    public function headByNodeId(int|string $tenantKey, string $projectScope, string|int $nodeId): ?array
    {
        return $this->headsByNodeIds($tenantKey, $projectScope, [$nodeId])[(string) $nodeId] ?? null;
    }

    /**
     * Batch-load projection head metadata by node_id.
     *
     * @param  list<string|int>  $nodeIds
     * @return array<string, array{generation: int, position: int, build_id: string, projector_version: int, node_id: string|int|null, revision_id: string|int|null, publication_state: string}>
     */
    public function headsByNodeIds(int|string $tenantKey, string $projectScope, array $nodeIds): array
    {
        $filtered = array_values(array_unique(array_filter(
            $nodeIds,
            static fn (string|int $id): bool => $id !== '',
        )));
        if ($filtered === []) {
            return [];
        }

        $rows = $this->database->connection()
            ->table($this->vaulterDbOptions->table('ai_text_projection_heads'))
            ->where('tenant_id', $tenantKey)
            ->where('project_scope', $projectScope)
            ->whereIn('node_id', $filtered)
            ->orderByDesc('source_generation')
            ->orderByDesc('source_position')
            ->get([
                'source_generation',
                'source_position',
                'build_id',
                'projector_version',
                'node_id',
                'revision_id',
                'publication_state',
            ]);

        $heads = [];
        foreach ($rows as $row) {
            $normalized = $this->normalizeHeadRow($row);
            if ($normalized['node_id'] !== null) {
                $heads[(string) $normalized['node_id']] ??= $normalized;
            }
        }

        return $heads;
    }

    /**
     * @return array{generation: int, position: int, build_id: string, projector_version: int, node_id: string|int|null, revision_id: string|int|null, publication_state: string}
     */
    private function normalizeHeadRow(object $row): array
    {
        $nodeRaw = QueryRecord::raw($row, 'node_id');
        $revRaw = QueryRecord::raw($row, 'revision_id');
        $publicationState = QueryRecord::str($row, 'publication_state', 'published');

        return [
            'generation' => QueryRecord::int($row, 'source_generation'),
            'position' => QueryRecord::int($row, 'source_position'),
            'build_id' => QueryRecord::str($row, 'build_id'),
            'projector_version' => QueryRecord::int($row, 'projector_version'),
            'node_id' => is_int($nodeRaw) || is_string($nodeRaw) ? $nodeRaw : null,
            'revision_id' => is_int($revRaw) || is_string($revRaw) ? $revRaw : null,
            'publication_state' => $publicationState !== '' ? $publicationState : 'published',
        ];
    }

    /**
     * Read outline / keyword-filtered entries bound to one published (generation, build_id) snapshot.
     *
     * @param  array<string,true>  $hiddenIds
     * @param  array<string,list<string>>  $visiblePaths
     * @return array{marker: Marker, build_id: string, blocks: list<array{block_id: string, path: list<string>, snippet: string, ordinal: int}>, truncated: bool, next_cursor: ?string}|null
     */
    public function readOutline(
        CallContext $context,
        int|string $tenantKey,
        string $projectScope,
        string|int $documentId,
        string $resourceId,
        ?string $query,
        int $limit,
        ?string $cursor,
        array $hiddenIds = [],
        array $visiblePaths = [],
    ): ?array {
        $queryString = $query ?? '';
        $cursorData = null;
        $afterOrdinal = -1;
        if ($cursor !== null) {
            $cursorData = $this->decodeCursor($context, $cursor, $resourceId, $queryString);
            $afterOrdinal = $cursorData['last_ordinal'];
        }

        $headsTable = $this->vaulterDbOptions->table('ai_text_projection_heads');
        $blocksTable = $this->vaulterDbOptions->table('ai_text_blocks');
        $trimmedQuery = trim($queryString);
        $driver = $this->database->driver();
        $terms = $trimmedQuery === '' ? [] : $this->tokenize($trimmedQuery);

        if ($trimmedQuery !== '' && $terms === []) {
            $headRow = $this->database->connection()
                ->table($headsTable)
                ->where('tenant_id', $tenantKey)
                ->where('project_scope', $projectScope)
                ->where('document_id', $documentId)
                ->first(['source_generation', 'source_position', 'build_id']);

            if ($headRow === null) {
                return null;
            }

            $generation = QueryRecord::int($headRow, 'source_generation');
            $position = QueryRecord::int($headRow, 'source_position');
            $buildId = QueryRecord::str($headRow, 'build_id');
            if ($cursorData !== null && ($cursorData['build_id'] !== $buildId || $cursorData['generation'] !== $generation || $cursorData['position'] !== $position)) {
                throw OfficeException::cursorExpired('Projection build changed; restart outline read.');
            }

            return [
                'marker' => new Marker($generation, $position),
                'build_id' => $buildId,
                'blocks' => [],
                'truncated' => false,
                'next_cursor' => null,
            ];
        }

        // Read head and matching blocks in one atomic LEFT JOIN statement so build publication
        // between a separate head() check and block query cannot silently return an empty page.
        $builder = $this->database->connection()
            ->table($headsTable.' as h')
            ->leftJoin($blocksTable.' as b', static function (JoinClause $join) use ($afterOrdinal, $trimmedQuery, $driver, $hiddenIds): void {
                $join->on('b.tenant_id', '=', 'h.tenant_id')
                    ->on('b.project_scope', '=', 'h.project_scope')
                    ->on('b.document_id', '=', 'h.document_id')
                    ->on('b.source_generation', '=', 'h.source_generation')
                    ->on('b.build_id', '=', 'h.build_id')
                    ->where('b.ordinal', '>', $afterOrdinal);

                if ($hiddenIds !== []) {
                    $join->whereNotIn('b.block_id', array_keys($hiddenIds));
                } elseif ($trimmedQuery !== '' && $driver === 'pgsql') {
                    $join->whereRaw(self::PG_MATCH, [$trimmedQuery]);
                }
            })
            ->where('h.tenant_id', $tenantKey)
            ->where('h.project_scope', $projectScope)
            ->where('h.document_id', $documentId)
            ->orderBy('b.ordinal');

        $cols = [
            'h.source_generation',
            'h.source_position',
            'h.build_id',
            'b.block_id',
            'b.ordinal',
            'b.node_kind',
            'b.heading_path',
            'b.heading_block_ids',
            'b.search_text',
            'b.formatted_node',
        ];

        $rows = ($trimmedQuery !== '' && ($driver !== 'pgsql' || $hiddenIds !== []))
            ? $builder->get($cols)
            : $builder->limit($limit + 1)->get($cols);

        $firstRow = $rows->first();
        if ($firstRow === null) {
            return null;
        }

        $generation = QueryRecord::int($firstRow, 'source_generation');
        $position = QueryRecord::int($firstRow, 'source_position');
        $buildId = QueryRecord::str($firstRow, 'build_id');

        if ($cursorData !== null && ($cursorData['build_id'] !== $buildId || $cursorData['generation'] !== $generation || $cursorData['position'] !== $position)) {
            throw OfficeException::cursorExpired('Projection build changed; restart outline read.');
        }

        $entries = [];
        $lastOrdinal = $afterOrdinal;
        $hasMore = false;

        foreach ($rows as $row) {
            if (QueryRecord::raw($row, 'block_id') === null) {
                continue;
            }
            $entry = null;
            if ($trimmedQuery !== '' && ($driver !== 'pgsql' || $hiddenIds !== [])) {
                if ($hiddenIds !== []) {
                    $entry = $this->formatOutlineEntry($row, $hiddenIds, $visiblePaths, $visibleText);
                    $searchLower = mb_strtolower($visibleText);
                } else {
                    $searchLower = mb_strtolower(QueryRecord::str($row, 'search_text'));
                }
                if (! $this->matchesAllTerms($searchLower, $terms)) {
                    continue;
                }
            }
            if (count($entries) >= $limit) {
                $hasMore = true;
                break;
            }
            $entries[] = $entry ?? $this->formatOutlineEntry($row, $hiddenIds, $visiblePaths);
            $lastOrdinal = QueryRecord::int($row, 'ordinal');
        }

        $nextCursor = $hasMore
            ? $this->encodeCursor($context, $resourceId, $queryString, $generation, $position, $buildId, $lastOrdinal)
            : null;

        return [
            'marker' => new Marker($generation, $position),
            'build_id' => $buildId,
            'blocks' => $entries,
            'truncated' => $hasMore,
            'next_cursor' => $nextCursor,
        ];
    }

    /**
     * Read a single formatted block atomically joined to the active published head.
     *
     * @return array{marker: Marker, block: array<string, mixed>, segments: list<array{text: string, marks: list<string>, href?: string}>}|null
     */
    public function readBlock(
        int|string $tenantKey,
        string $projectScope,
        string|int $documentId,
        string $blockId,
    ): ?array {
        $headsTable = $this->vaulterDbOptions->table('ai_text_projection_heads');
        $blocksTable = $this->vaulterDbOptions->table('ai_text_blocks');

        $row = $this->database->connection()
            ->table($blocksTable.' as b')
            ->join($headsTable.' as h', static function (JoinClause $join): void {
                $join->on('b.tenant_id', '=', 'h.tenant_id')
                    ->on('b.project_scope', '=', 'h.project_scope')
                    ->on('b.document_id', '=', 'h.document_id')
                    ->on('b.source_generation', '=', 'h.source_generation')
                    ->on('b.build_id', '=', 'h.build_id');
            })
            ->where('h.tenant_id', $tenantKey)
            ->where('h.project_scope', $projectScope)
            ->where('h.document_id', $documentId)
            ->where('b.block_id', $blockId)
            ->first(['b.formatted_node', 'h.source_generation', 'h.source_position']);

        if ($row === null) {
            return null;
        }

        $decoded = json_decode(QueryRecord::str($row, 'formatted_node'), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        $segments = RichTextBlockExtractor::wireSegmentsFromFormattedNode($decoded, includeHref: true);

        return [
            'marker' => new Marker(QueryRecord::int($row, 'source_generation'), QueryRecord::int($row, 'source_position')),
            'block' => $decoded,
            'segments' => $segments,
        ];
    }

    /**
     * Return matching document IDs from v_ai_text_blocks for search enrichment within a scope.
     *
     * @return list<string|int>
     */
    public function searchMatchingDocumentIds(
        int|string $tenantKey,
        string $projectScope,
        string $query,
        ?int $limit = null,
    ): array {
        $hits = $this->searchMatchingProvenance(
            tenantKey: $tenantKey,
            projectScope: $projectScope,
            query: $query,
            limit: $limit,
            maxMatchesPerDoc: 1,
        );

        return array_map(
            static fn (array $hit): string|int => $hit['document_id'],
            $hits,
        );
    }

    /**
     * Search projection blocks matching the query within scope and return provenance + top block citations.
     *
     * @return list<SearchHit>
     */
    public function searchMatchingProvenance(
        int|string $tenantKey,
        string $projectScope,
        string $query,
        ?int $limit = null,
        int $maxMatchesPerDoc = 3,
        bool $includeMatches = true,
        int|string|null $afterDocumentId = null,
    ): array {
        $trimmed = trim($query);
        if ($trimmed === '' || ($limit !== null && $limit < 1)) {
            return [];
        }

        $terms = $this->tokenize($trimmed);
        if ($terms === []) {
            return [];
        }

        $headsTable = $this->vaulterDbOptions->table('ai_text_projection_heads');
        $blocksTable = $this->vaulterDbOptions->table('ai_text_blocks');

        $builder = $this->database->connection()
            ->table($blocksTable.' as b')
            ->join($headsTable.' as h', static function (JoinClause $join): void {
                $join->on('b.tenant_id', '=', 'h.tenant_id')
                    ->on('b.project_scope', '=', 'h.project_scope')
                    ->on('b.document_id', '=', 'h.document_id')
                    ->on('b.source_generation', '=', 'h.source_generation')
                    ->on('b.build_id', '=', 'h.build_id');
            })
            ->where('h.tenant_id', $tenantKey)
            ->where('h.project_scope', $projectScope);
        if ($afterDocumentId !== null) {
            $builder->where('h.document_id', '>', $afterDocumentId);
        }

        $columns = [
            'h.document_id',
            'h.node_id',
            'h.revision_id',
            'h.source_generation',
            'h.source_position',
            'h.publication_state',
            'b.ordinal',
        ];
        $cap = $includeMatches ? max(1, $maxMatchesPerDoc) : 1;
        $isPgsql = $this->database->driver() === 'pgsql';
        if ($isPgsql) {
            // Bound both documents and citations before joining the formatted payload.
            $ranked = $builder->whereRaw(self::PG_MATCH, [$trimmed])
                ->select([...$columns, 'h.tenant_id', 'h.project_scope', 'h.build_id'])
                ->selectRaw('row_number() over (partition by h.document_id order by b.ordinal) as block_rank')
                ->selectRaw('dense_rank() over (order by h.document_id) as document_rank');
            $page = $this->database->connection()->query()->fromSub($ranked, 'ranked')
                ->where('block_rank', '<=', $cap)
                ->orderBy('document_id')->orderBy('ordinal');
            if ($limit !== null) {
                $page->where('document_rank', '<=', $limit)->limit($limit * $cap);
            }
            if ($includeMatches) {
                $page = $this->database->connection()->query()->fromSub($page, 'm')
                    ->join($blocksTable.' as b', static function (JoinClause $join): void {
                        $join->on('b.tenant_id', '=', 'm.tenant_id')
                            ->on('b.project_scope', '=', 'm.project_scope')
                            ->on('b.document_id', '=', 'm.document_id')
                            ->on('b.source_generation', '=', 'm.source_generation')
                            ->on('b.build_id', '=', 'm.build_id')
                            ->on('b.ordinal', '=', 'm.ordinal');
                    })
                    ->select(['m.*', 'b.block_id', 'b.heading_path', 'b.formatted_node'])
                    ->orderBy('m.document_id')->orderBy('m.ordinal');
            }
            $rows = $page->get();
        } else {
            $builder->select([...$columns, 'b.search_text'])->orderBy('h.document_id')->orderBy('b.ordinal');
            if ($includeMatches) {
                $builder->addSelect(['b.block_id', 'b.heading_path', 'b.formatted_node']);
            }
            $rows = $this->fallbackSearchRows($builder, $limit === null ? null : $limit * $cap);
        }

        /** @var array<string, SearchHit> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $docRaw = QueryRecord::raw($row, 'document_id');
            if (! is_int($docRaw) && ! is_string($docRaw)) {
                continue;
            }
            $docKey = (string) $docRaw;
            if ($limit !== null && count($grouped) >= $limit && ! isset($grouped[$docKey])) {
                break;
            }
            if (! $isPgsql && ! $this->matchesSearchTerms(QueryRecord::str($row, 'search_text'), $terms)) {
                continue;
            }

            if (! isset($grouped[$docKey])) {
                $nodeRaw = QueryRecord::raw($row, 'node_id');
                $revRaw = QueryRecord::raw($row, 'revision_id');
                $pubState = QueryRecord::str($row, 'publication_state', 'published');

                $grouped[$docKey] = [
                    'document_id' => $docRaw,
                    'node_id' => is_int($nodeRaw) || is_string($nodeRaw) ? $nodeRaw : null,
                    'revision_id' => is_int($revRaw) || is_string($revRaw) ? $revRaw : null,
                    'generation' => QueryRecord::int($row, 'source_generation'),
                    'position' => QueryRecord::int($row, 'source_position'),
                    'publication_state' => $pubState !== '' ? $pubState : 'published',
                    'matches' => [],
                ];
            }

            if (! $includeMatches || count($grouped[$docKey]['matches']) >= $cap) {
                continue;
            }

            $formatted = $this->formatOutlineEntry($row);
            $match = [
                'kind' => 'document_block',
                'block_id' => $formatted['block_id'],
                'snippet' => $formatted['snippet'],
                'ordinal' => $formatted['ordinal'],
            ];
            if ($formatted['path'] !== []) {
                $match['path'] = $formatted['path'];
            }
            $grouped[$docKey]['matches'][] = $match;
        }

        return array_values($grouped);
    }

    /**
     * PHP tokenization may reject an entire batch or split a document across batches.
     *
     * @return Generator<int, object>
     */
    private function fallbackSearchRows(Builder $builder, ?int $rowLimit): Generator
    {
        if ($rowLimit === null) {
            yield from $builder->get();

            return;
        }

        $page = $builder->limit($rowLimit);
        do {
            $rows = $page->get();
            yield from $rows;
            $last = $rows->last();
            if ($last === null || $rows->count() < $rowLimit) {
                return;
            }
            $page = (clone $builder)->whereRowValues(
                ['h.document_id', 'b.ordinal'], '>', [QueryRecord::raw($last, 'document_id'), QueryRecord::int($last, 'ordinal')],
            );
        } while (true);
    }

    /**
     * @param  array<string,true>  $hiddenIds
     * @param  array<string,list<string>>  $visiblePaths
     *
     * @param-out string $visibleText
     *
     * @return array{block_id: string, path: list<string>, snippet: string, ordinal: int}
     */
    private function formatOutlineEntry(object $row, array $hiddenIds = [], array $visiblePaths = [], ?string &$visibleText = null): array
    {
        $headingRaw = json_decode(QueryRecord::str($row, 'heading_path', '[]'), true, 512, JSON_THROW_ON_ERROR);
        $path = [];
        if (is_array($headingRaw)) {
            foreach ($headingRaw as $item) {
                if (is_string($item) && $item !== '') {
                    $path[] = $item;
                }
            }
        }

        $nodeRaw = json_decode(QueryRecord::str($row, 'formatted_node', '{}'), true, 512, JSON_THROW_ON_ERROR);
        $plain = '';
        if (is_array($nodeRaw)) {
            /** @var array<string, mixed> $nodeRaw */
            $segments = RichTextBlockExtractor::wireSegmentsFromFormattedNode($nodeRaw);
            foreach ($segments as $segment) {
                $plain .= $segment['text'];
            }
        }

        if ($hiddenIds !== []) {
            $ids = json_decode(QueryRecord::str($row, 'heading_block_ids', '[]'), true);
            $ids = is_array($ids) && array_is_list($ids) ? $ids : [];
            $path = count($ids) === count($path) && in_array(null, $ids, true) && isset($hiddenIds[''])
                ? ($visiblePaths[QueryRecord::str($row, 'block_id')] ?? [])
                : RichTextBlockExtractor::visiblePath($path, $ids, $hiddenIds);
        }
        $visibleText = trim(implode(' ', [...$path, $plain]));

        return [
            'block_id' => QueryRecord::str($row, 'block_id'),
            'path' => $path,
            'snippet' => $this->buildSnippet($plain !== '' ? $plain : $visibleText),
            'ordinal' => QueryRecord::int($row, 'ordinal'),
        ];
    }

    /**
     * Recheck candidate hits against approved blocks, never the mutable working index.
     *
     * @param  list<ExtractedTextBlock>  $blocks
     * @return list<array{kind: 'document_block', block_id: string, snippet: string, ordinal: int, path?: list<string>}>
     */
    public function publishedMatches(array $blocks, string $query): array
    {
        $query = trim($query);
        $terms = $this->tokenize($query);
        if ($terms === [] || $blocks === []) {
            return [];
        }

        // Reuse the indexed predicate on visible text in one query per snapshot.
        $isPgsql = $this->database->driver() === 'pgsql';
        if ($isPgsql) {
            $rows = $this->database->connection()->query()
                ->fromRaw('jsonb_array_elements_text(?::jsonb) WITH ORDINALITY AS b(search_text, position)', [
                    json_encode(array_column($blocks, 'searchText'), JSON_THROW_ON_ERROR),
                ])
                ->whereRaw(self::PG_MATCH, [$query])
                ->orderBy('position')
                ->limit(3)
                ->get(['position']);
            $blocks = $rows->map(static fn (object $row): ExtractedTextBlock => $blocks[QueryRecord::int($row, 'position') - 1]);
        }

        $matches = [];
        foreach ($blocks as $block) {
            if (! $isPgsql && ! $this->matchesSearchTerms($block->searchText, $terms)) {
                continue;
            }
            $match = [
                'kind' => 'document_block',
                'block_id' => $block->blockId,
                'snippet' => $this->buildSnippet($block->plainText !== '' ? $block->plainText : $block->searchText),
                'ordinal' => $block->ordinal,
            ];
            if ($block->headingPath !== []) {
                $match['path'] = $block->headingPath;
            }
            $matches[] = $match;
            if (count($matches) === 3) {
                break;
            }
        }

        return $matches;
    }

    /** @param list<string> $terms */
    private function matchesSearchTerms(string $text, array $terms): bool
    {
        return array_diff($terms, $this->tokenize($text)) === [];
    }

    private function buildSnippet(string $text): string
    {
        $maxChars = $this->config->get('vaulter-ai-documents.read.snippet_max_chars', 140);
        $limit = is_int($maxChars) && $maxChars > 10 ? $maxChars : 140;
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($normalized) <= $limit) {
            return $normalized;
        }

        return rtrim(mb_substr($normalized, 0, $limit - 1)).'…';
    }

    /** @return list<string> */
    private function tokenize(string $query): array
    {
        $parts = preg_split('/[^\p{L}\p{N}_-]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? array_values(array_unique($parts)) : [];
    }

    /** @param list<string> $terms */
    private function matchesAllTerms(string $haystackLower, array $terms): bool
    {
        foreach ($terms as $term) {
            if (! str_contains($haystackLower, $term)) {
                return false;
            }
        }

        return $terms !== [];
    }

    public function cursorAfter(
        CallContext $context,
        string $resourceId,
        ?string $query,
        Marker $marker,
        string $buildId,
        int $ordinal,
    ): string {
        return $this->encodeCursor($context, $resourceId, $query ?? '', $marker->generation, $marker->position, $buildId, $ordinal);
    }

    private function encodeCursor(
        CallContext $context,
        string $resourceId,
        string $query,
        int $generation,
        int $position,
        string $buildId,
        int $lastOrdinal,
    ): string {
        $ttl = $this->config->get('vaulter-ai.limits.read_token_ttl_seconds', 900);
        $ttlSeconds = is_int($ttl) && $ttl > 0 ? $ttl : 900;
        $exp = $this->clock->now()->getTimestamp() + $ttlSeconds;

        $payload = $this->b64uEncode(json_encode([
            'v' => 1,
            'g' => $generation,
            'p' => $position,
            'b' => $buildId,
            'o' => $lastOrdinal,
            'q' => hash('sha256', $query),
            'exp' => $exp,
        ], JSON_THROW_ON_ERROR));

        $mac = $this->cipher->signMac($this->macInput($context, $resourceId, $payload));

        return $payload.'.'.$this->b64uEncode($mac);
    }

    /**
     * @return array{generation: int, position: int, build_id: string, last_ordinal: int}
     */
    private function decodeCursor(
        CallContext $context,
        string $cursor,
        string $resourceId,
        string $query,
    ): array {
        $parts = explode('.', $cursor, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw OfficeException::cursorExpired();
        }

        [$payload, $encodedMac] = $parts;
        $mac = $this->b64uDecode($encodedMac);
        if ($mac === null || ! $this->cipher->verifyMac($this->macInput($context, $resourceId, $payload), $mac)) {
            throw OfficeException::cursorExpired();
        }

        $json = $this->b64uDecode($payload);
        if ($json === null) {
            throw OfficeException::cursorExpired();
        }

        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw OfficeException::cursorExpired();
        }

        if (
            ! is_array($data)
            || ($data['v'] ?? null) !== 1
            || ! is_int($data['g'] ?? null)
            || ! is_int($data['p'] ?? null)
            || ! is_string($data['b'] ?? null)
            || $data['b'] === ''
            || ! is_int($data['o'] ?? null)
            || ! is_string($data['q'] ?? null)
            || ! hash_equals($data['q'], hash('sha256', $query))
            || ! is_int($data['exp'] ?? null)
            || $data['exp'] <= $this->clock->now()->getTimestamp()
        ) {
            throw OfficeException::cursorExpired();
        }

        return [
            'generation' => $data['g'],
            'position' => $data['p'],
            'build_id' => $data['b'],
            'last_ordinal' => $data['o'],
        ];
    }

    private function macInput(CallContext $context, string $resourceId, string $payload): string
    {
        return implode("\0", [
            'text-outline-cursor-v1',
            $payload,
            $context->tenantId,
            $context->projectScope,
            $context->effectiveSubject,
            $resourceId,
        ]);
    }

    private function b64uEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function b64uDecode(string $encoded): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $encoded) !== 1) {
            return null;
        }
        $pad = (4 - (strlen($encoded) % 4)) % 4;
        $decoded = base64_decode(strtr($encoded.str_repeat('=', $pad), '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}

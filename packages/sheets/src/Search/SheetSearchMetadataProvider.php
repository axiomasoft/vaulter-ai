<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Search;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Override;
use stdClass;
use Throwable;
use Vaulter\Ai\Core\Contracts\SearchCitationProvider;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Ai\Sheets\Host\WorkbookSnapshot;
use Vaulter\Sheets\Contracts\WorkbookCatalogReader;
use Vaulter\Sheets\Data\WorkbookProblem;

/**
 * Extracts normalized `sheet_ref` search match citations from authorized workbook metadata
 * (sheet titles, table IDs, and column header titles).
 *
 * @phpstan-import-type CatalogMetadata from WorkbookCatalogReader
 */
final readonly class SheetSearchMetadataProvider implements SearchCitationProvider
{
    private const int MAX_BATCH_NODES = 50;

    private const int MAX_CITATIONS = 10;

    public function __construct(
        private SheetDocumentAccess $access,
        private ?WorkbookCatalogReader $catalogReader = null,
    ) {}

    /**
     * @param  list<ResourceEntry>  $entries
     * @return array<string, list<array<string, mixed>>>
     */
    #[Override]
    public function citationsFor(CallContext $context, ?string $query, array $entries): array
    {
        $trimmed = trim($query ?? '');
        if ($trimmed === '' || $entries === []) {
            return [];
        }

        $queryLower = mb_strtolower($trimmed);
        $splitTerms = preg_split('/[^\p{L}\p{N}_-]+/u', $queryLower, -1, PREG_SPLIT_NO_EMPTY);
        $terms = is_array($splitTerms) ? array_values(array_unique($splitTerms)) : [$queryLower];

        $sheetEntries = array_values(array_filter(
            $entries,
            static fn (ResourceEntry $entry): bool => $entry->resourceType === ResourceType::Sheet,
        ));
        if ($sheetEntries === []) {
            return [];
        }

        if ($this->catalogReader !== null && $context->actor instanceof Authorizable) {
            return $this->batchCitations($context->actor, $context, $sheetEntries, $queryLower, $terms);
        }

        $citations = [];
        foreach ($sheetEntries as $entry) {
            try {
                $workbooks = $this->access->workbooks($context, $entry);
                $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($entry->resourceId));
            } catch (Throwable) {
                continue;
            }

            $matches = $this->extractWorkbookMatches($catalog['workbook'] ?? null, $queryLower, $terms);
            if ($matches !== []) {
                $citations[$entry->resourceId] = $matches;
            }
        }

        return $citations;
    }

    /**
     * @param  list<ResourceEntry>  $sheetEntries
     * @param  list<string>  $terms
     * @return array<string, list<array<string, mixed>>>
     */
    private function batchCitations(
        Authorizable $actor,
        CallContext $context,
        array $sheetEntries,
        string $queryLower,
        array $terms,
    ): array {
        $nodesByDrive = [];
        $total = 0;
        $batches = [];
        $seen = [];

        foreach ($sheetEntries as $entry) {
            $driveId = $entry->driveId ?? $context->driveId;
            if (! is_string($driveId) || $driveId === '' || isset($seen[$entry->resourceId])) {
                continue;
            }
            $seen[$entry->resourceId] = true;
            $nodesByDrive[$driveId][] = $entry->resourceId;
            $total++;
            if ($total >= self::MAX_BATCH_NODES) {
                $batches[] = $nodesByDrive;
                $nodesByDrive = [];
                $total = 0;
            }
        }
        if ($nodesByDrive !== []) {
            $batches[] = $nodesByDrive;
        }

        $citations = [];
        foreach ($batches as $batch) {
            foreach ($this->fetchBatch($actor, $batch) as $nodeId => $metadata) {
                $matches = $this->extractCatalogMetadataMatches($metadata, $queryLower, $terms);
                if ($matches !== []) {
                    $citations[(string) $nodeId] = $matches;
                }
            }
        }

        return $citations;
    }

    /**
     * @param  array<array-key, list<string>>  $nodesByDrive
     * @return array<array-key, CatalogMetadata>
     */
    private function fetchBatch(Authorizable $actor, array $nodesByDrive): array
    {
        if ($this->catalogReader === null) {
            return [];
        }

        try {
            return $this->catalogReader->catalogMany($actor, $nodesByDrive);
        } catch (WorkbookProblem $problem) {
            if ($problem->problem !== 'limit_exceeded') {
                return [];
            }

            $flat = [];
            foreach ($nodesByDrive as $driveId => $nodeIds) {
                foreach ($nodeIds as $nodeId) {
                    $flat[] = [(string) $driveId, $nodeId];
                }
            }
            if (count($flat) <= 1) {
                return [];
            }

            $mid = intdiv(count($flat), 2);
            $left = [];
            $right = [];
            foreach (array_slice($flat, 0, $mid) as [$driveId, $nodeId]) {
                $left[$driveId][] = $nodeId;
            }
            foreach (array_slice($flat, $mid) as [$driveId, $nodeId]) {
                $right[$driveId][] = $nodeId;
            }

            return $this->fetchBatch($actor, $left) + $this->fetchBatch($actor, $right);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  CatalogMetadata  $metadata
     * @param  list<string>  $terms
     * @return list<array<string, mixed>>
     */
    private function extractCatalogMetadataMatches(array $metadata, string $queryLower, array $terms): array
    {
        $sheets = $metadata['sheets'];
        $matches = [];

        foreach ($metadata['tables'] as $tableId => $table) {
            $tableIdStr = (string) $tableId;
            $sheetId = $table['sheet_id'];
            $sheetTitle = is_string($sheets[$sheetId] ?? null) && $sheets[$sheetId] !== '' ? $sheets[$sheetId] : $sheetId;
            $matchedColumn = false;

            foreach ($table['columns'] as $columnId => $header) {
                $colIdStr = (string) $columnId;
                $colTitle = $header !== '' ? $header : $colIdStr;
                $haystack = mb_strtolower($sheetTitle.' '.$tableIdStr.' '.$colIdStr.' '.$colTitle);

                if (str_contains(mb_strtolower($colTitle), $queryLower)
                    || str_contains(mb_strtolower($colIdStr), $queryLower)
                    || (count($terms) > 1 && self::matchesAllTerms($haystack, $terms))) {
                    $matchedColumn = true;
                    $matches[] = [
                        'kind' => 'sheet_ref',
                        'sheet_id' => $sheetId,
                        'table_id' => $tableIdStr,
                        'column_id' => $colIdStr,
                        'snippet' => "{$sheetTitle} / {$colTitle}",
                    ];
                    if (count($matches) >= self::MAX_CITATIONS) {
                        return $matches;
                    }
                }
            }

            if (! $matchedColumn) {
                $tableHaystack = mb_strtolower($sheetTitle.' '.$sheetId.' '.$tableIdStr);
                if (str_contains($tableHaystack, $queryLower) || self::matchesAllTerms($tableHaystack, $terms)) {
                    $matches[] = [
                        'kind' => 'sheet_ref',
                        'sheet_id' => $sheetId,
                        'table_id' => $tableIdStr,
                        'snippet' => "{$sheetTitle} ({$tableIdStr})",
                    ];
                    if (count($matches) >= self::MAX_CITATIONS) {
                        return $matches;
                    }
                }
            }
        }

        return $matches;
    }

    /**
     * @param  list<string>  $terms
     * @return list<array<string, mixed>>
     */
    private function extractWorkbookMatches(mixed $workbook, string $queryLower, array $terms): array
    {
        if (! $workbook instanceof stdClass || ! is_array($workbook->tables ?? null)) {
            return [];
        }

        $matches = [];
        foreach ($workbook->tables as $table) {
            if (! $table instanceof stdClass || ! is_string($table->sheet_id ?? null) || ! is_string($table->table_id ?? null)) {
                continue;
            }

            $sheetObj = WorkbookSnapshot::sheetObject($workbook, $table->sheet_id);
            $sheetTitle = $sheetObj !== null && is_string($sheetObj->name ?? null) ? $sheetObj->name : $table->sheet_id;
            $cellData = WorkbookSnapshot::sheetCellData($workbook, $table->sheet_id);
            $headerRow = is_int($table->header_row ?? null) ? $table->header_row : 1;

            $columns = is_array($table->columns ?? null) ? $table->columns : [];
            usort($columns, static fn (mixed $a, mixed $b): int => ((is_object($a) && is_int($a->column ?? null)) ? $a->column : 0)
                <=> ((is_object($b) && is_int($b->column ?? null)) ? $b->column : 0));

            $matchedColumn = false;
            foreach ($columns as $col) {
                if (! $col instanceof stdClass || ! is_string($col->column_id ?? null) || ! is_int($col->column ?? null)) {
                    continue;
                }
                $headerCell = WorkbookSnapshot::rawCell($cellData, $headerRow, $col->column);
                $headerVal = $headerCell !== null ? ($headerCell->v ?? null) : null;
                $colTitle = is_scalar($headerVal) && (string) $headerVal !== '' ? (string) $headerVal : $col->column_id;
                $haystack = mb_strtolower($sheetTitle.' '.$table->table_id.' '.$col->column_id.' '.$colTitle);

                if (str_contains(mb_strtolower($colTitle), $queryLower)
                    || str_contains(mb_strtolower($col->column_id), $queryLower)
                    || (count($terms) > 1 && self::matchesAllTerms($haystack, $terms))) {
                    $matchedColumn = true;
                    $matches[] = [
                        'kind' => 'sheet_ref',
                        'sheet_id' => $table->sheet_id,
                        'table_id' => $table->table_id,
                        'column_id' => $col->column_id,
                        'snippet' => "{$sheetTitle} / {$colTitle}",
                    ];
                    if (count($matches) >= self::MAX_CITATIONS) {
                        return $matches;
                    }
                }
            }

            if (! $matchedColumn) {
                $tableHaystack = mb_strtolower($sheetTitle.' '.$table->sheet_id.' '.$table->table_id);
                if (str_contains($tableHaystack, $queryLower) || self::matchesAllTerms($tableHaystack, $terms)) {
                    $matches[] = [
                        'kind' => 'sheet_ref',
                        'sheet_id' => $table->sheet_id,
                        'table_id' => $table->table_id,
                        'snippet' => "{$sheetTitle} ({$table->table_id})",
                    ];
                    if (count($matches) >= self::MAX_CITATIONS) {
                        return $matches;
                    }
                }
            }
        }

        return $matches;
    }

    /** @param  list<string>  $terms */
    private static function matchesAllTerms(string $haystack, array $terms): bool
    {
        return array_all($terms, fn (string $term): bool => str_contains($haystack, $term));
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Search;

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

/**
 * Extracts normalized `sheet_ref` search match citations from authorized workbook metadata
 * (sheet titles, table IDs, and column header titles).
 */
final readonly class SheetSearchMetadataProvider implements SearchCitationProvider
{
    public function __construct(
        private SheetDocumentAccess $access,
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

        $citations = [];
        foreach ($entries as $entry) {
            if ($entry->resourceType !== ResourceType::Sheet) {
                continue;
            }

            try {
                $workbooks = $this->access->workbooks($context, $entry);
                $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($entry->resourceId));
            } catch (Throwable) {
                continue;
            }

            $workbook = $catalog['workbook'] ?? null;
            $matches = $this->extractWorkbookMatches($workbook, $queryLower, $terms);
            if ($matches !== []) {
                $citations[$entry->resourceId] = $matches;
            }
        }

        return $citations;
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
                    if (count($matches) >= 10) {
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
                    if (count($matches) >= 10) {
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
        foreach ($terms as $term) {
            if (! str_contains($haystack, $term)) {
                return false;
            }
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Read;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\CurrentResourceMarker;
use Vaulter\Ai\Core\Contracts\ListsAdditionalReadSelectors;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\ReadPhaseObserver;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Sheets\Host\DriveWorkbookOperations;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Ai\Sheets\Host\WorkbookSnapshot;
use Vaulter\Ai\Sheets\Writing\SheetCommandOwner;
use Vaulter\Documents\Data\Documents\DocumentMetadata;
use Vaulter\Sheets\Contracts\WorkbookRangeReader;

/**
 * Authorized ResourceReader for Vaulter spreadsheets supporting sheet_catalog, sheet_table, and opt-in
 * sheet_range selectors with stable ID resolution, bounded pagination, and after_receipt barriers.
 */
final readonly class SheetReader implements CurrentResourceMarker, ListsAdditionalReadSelectors, ListsReadSelectors, ResourceReader
{
    /** @var list<string> */
    private const array RANGE_FIELDS = [
        'value',
        'formula',
        'literal',
        'display_text',
        'number_format',
        'calc_error',
        'calculated_position',
    ];

    /** @var list<string> */
    private const array DEFAULT_RANGE_FIELDS = ['value', 'formula'];

    public function __construct(
        private SheetDocumentAccess $access,
        private OwnerRoutes $routes,
        private PayloadCipher $cipher,
        private Clock $clock,
        private ConfigRepository $config,
        private ?ReadPhaseObserver $observer = null,
    ) {}

    public function resourceType(): ResourceType
    {
        return ResourceType::Sheet;
    }

    /**
     * @return list<string>
     */
    public function baseSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        return ['sheet_catalog', 'sheet_table'];
    }

    /**
     * @return list<string>
     */
    public function additionalSelectors(CallContext $context, ?ResourceEntry $resource = null): array
    {
        if ($this->config->get('vaulter-ai-sheets.range_read.enabled', false) !== true) {
            return [];
        }

        if ($resource !== null) {
            try {
                $workbooks = $this->access->workbooks($context, $resource);

                return $workbooks->supportsRangeRead() ? ['sheet_range'] : [];
            } catch (OfficeException) {
                return interface_exists(WorkbookRangeReader::class) ? ['sheet_range'] : [];
            }
        }

        return interface_exists(WorkbookRangeReader::class) ? ['sheet_range'] : [];
    }

    public function currentMarker(CallContext $context, ResourceEntry $resource): Marker
    {
        // Read the version counters without loading the workbook during approval.
        $meta = WorkbookProblemMapper::call(fn (): ?DocumentMetadata => $this->access->metadata($context, $resource));
        if ($meta !== null) {
            if ($meta->type !== 'vaulter/spreadsheet') {
                throw OfficeException::resourceUnavailable();
            }

            return new Marker($meta->generation, $meta->stateVersion);
        }

        $workbooks = $this->access->workbooks($context, $resource);
        $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($resource->resourceId));

        return WorkbookProblemMapper::marker($catalog['marker'] ?? null);
    }

    public function read(
        CallContext $context,
        ResourceEntry $resource,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
        ?string $afterReceipt,
    ): ReadPage {
        $kind = property_exists($selector, 'kind') ? $selector->kind : null;
        if (! is_string($kind) || ! in_array($kind, ['sheet_catalog', 'sheet_table', 'sheet_range'], true)) {
            throw OfficeException::invalidInput('SheetReader only accepts sheet_catalog, sheet_table, or sheet_range selectors.');
        }

        $workbooks = $this->access->workbooks($context, $resource);
        if ($kind === 'sheet_range') {
            return $this->readRangeSlice($context, $resource, $workbooks, $selector, $limit, $cursor, $afterReceipt);
        }

        $requiredMarker = $this->resolveAfterReceipt($context, $resource->resourceId, $workbooks, $afterReceipt);

        if ($kind === 'sheet_catalog') {
            return $this->readCatalog($context, $resource, $workbooks, $selector, $limit, $cursor, $requiredMarker);
        }

        return $this->readTableSlice($context, $resource, $workbooks, $selector, $limit, $cursor, $requiredMarker);
    }

    private function readCatalog(
        CallContext $context,
        ResourceEntry $resource,
        DriveWorkbookOperations $workbooks,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
        ?Marker $requiredMarker,
    ): ReadPage {
        if (array_diff(array_keys(get_object_vars($selector)), ['kind']) !== []) {
            throw OfficeException::invalidInput('sheet_catalog accepts only kind.');
        }

        $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($resource->resourceId));
        $marker = WorkbookProblemMapper::marker($catalog['marker'] ?? null);
        $this->assertMarkerSatisfiesReceipt($requiredMarker, $marker);

        $workbook = $catalog['workbook'] ?? null;
        $rawTables = is_object($workbook) && is_array($workbook->tables ?? null) ? $workbook->tables : [];

        $tables = [];
        foreach ($rawTables as $table) {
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

            $colEntries = [];
            foreach ($columns as $col) {
                if (! $col instanceof stdClass || ! is_string($col->column_id ?? null) || ! is_int($col->column ?? null)) {
                    continue;
                }
                $headerCell = WorkbookSnapshot::rawCell($cellData, $headerRow, $col->column);
                $headerVal = $headerCell !== null ? ($headerCell->v ?? null) : null;
                $colTitle = is_scalar($headerVal) && (string) $headerVal !== '' ? (string) $headerVal : $col->column_id;
                $colEntries[] = (object) [
                    'column_id' => $col->column_id,
                    'title' => $colTitle,
                ];
            }

            $tables[] = (object) [
                'sheet_id' => $table->sheet_id,
                'sheet_title' => $sheetTitle,
                'table_id' => $table->table_id,
                'table_title' => $table->table_id,
                'columns' => $colEntries,
            ];
        }

        $scopeHash = hash('sha256', 'sheet_catalog');
        $offset = $cursor !== null
            ? $this->decodeCursor($context, $resource->resourceId, $marker, $scopeHash, $cursor, count($tables))
            : 0;

        $effectiveLimit = $limit ?? $this->defaultRowLimit();
        $slice = array_slice($tables, $offset, $effectiveLimit);
        $nextOffset = $offset + count($slice);
        $hasMore = $nextOffset < count($tables);
        $nextCursor = $hasMore
            ? $this->encodeCursor($context, $resource->resourceId, $marker, $scopeHash, $nextOffset)
            : null;

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'sheet_catalog',
                'tables' => $slice,
            ],
            truncated: $hasMore,
            nextCursor: $nextCursor,
            selectorKind: 'sheet_catalog',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $hasMore && $cursor === null,
            selectorDependencies: ['scope' => 'sheet_catalog'],
        );
    }

    private function readTableSlice(
        CallContext $context,
        ResourceEntry $resource,
        DriveWorkbookOperations $workbooks,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
        ?Marker $requiredMarker,
    ): ReadPage {
        $this->observer?->phase('table_selector');
        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'sheet_id', 'table_id', 'columns', 'row_ids']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in sheet_table selector.');
        }

        $sheetId = $selector->sheet_id ?? null;
        $tableId = $selector->table_id ?? null;
        $rawColumns = $selector->columns ?? null;
        if (! is_string($sheetId) || $sheetId === '' || ! is_string($tableId) || $tableId === '' || ! is_array($rawColumns) || $rawColumns === []) {
            throw OfficeException::invalidInput('sheet_table requires non-empty sheet_id, table_id, and columns.');
        }

        $columns = [];
        foreach ($rawColumns as $colId) {
            if (! is_string($colId) || $colId === '' || in_array($colId, $columns, true)) {
                throw OfficeException::invalidInput('sheet_table.columns must contain unique non-empty strings.');
            }
            $columns[] = $colId;
        }

        $requestedRowIds = null;
        if (property_exists($selector, 'row_ids')) {
            if (! is_array($selector->row_ids) || $selector->row_ids === []) {
                throw OfficeException::invalidInput('sheet_table.row_ids must be a non-empty array of unique strings.');
            }
            $requestedRowIds = [];
            $seen = [];
            foreach ($selector->row_ids as $rowId) {
                if (! is_string($rowId) || $rowId === '' || isset($seen[$rowId])) {
                    throw OfficeException::invalidInput('sheet_table.row_ids must contain unique non-empty strings.');
                }
                $seen[$rowId] = true;
                $requestedRowIds[] = $rowId;
            }
        }

        $effectiveLimit = $limit ?? $this->defaultRowLimit();
        $scopeHash = hash('sha256', json_encode([
            'sheet_id' => $sheetId,
            'table_id' => $tableId,
            'columns' => $columns,
            'row_ids' => $requestedRowIds,
        ], JSON_THROW_ON_ERROR));

        if ($requestedRowIds !== null && $cursor === null && count($requestedRowIds) <= $effectiveLimit) {
            $this->observer?->phase('table_cells');
            $readResult = WorkbookProblemMapper::call(
                static fn (): array => $workbooks->readTable($resource->resourceId, $tableId, $columns, $requestedRowIds),
            );
            $this->observer?->phase('table_selector');
            $marker = WorkbookProblemMapper::marker($readResult['marker'] ?? null);
            $this->assertMarkerSatisfiesReceipt($requiredMarker, $marker);

            $liveTable = $readResult['table'] ?? null;
            if (! $liveTable instanceof stdClass || ($liveTable->sheet_id ?? null) !== $sheetId) {
                throw OfficeException::resourceUnavailable();
            }
            [$columnMap, $orderedBindings] = $this->resolveTableSlice($liveTable, $columns, $requestedRowIds);
            $offset = 0;
            $slicedBindings = $orderedBindings;
        } else {
            $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($resource->resourceId));
            $catalogMarker = WorkbookProblemMapper::marker($catalog['marker'] ?? null);
            $this->assertMarkerSatisfiesReceipt($requiredMarker, $catalogMarker);

            $workbook = $catalog['workbook'] ?? null;
            $table = WorkbookSnapshot::findTable($workbook, $sheetId, $tableId) ?? throw OfficeException::resourceUnavailable();
            [$columnMap, $orderedBindings] = $this->resolveTableSlice($table, $columns, $requestedRowIds);

            $offset = $cursor !== null
                ? $this->decodeCursor($context, $resource->resourceId, $catalogMarker, $scopeHash, $cursor, count($orderedBindings))
                : 0;

            $slicedBindings = array_slice($orderedBindings, $offset, $effectiveLimit);
            $sliceRowIds = [];
            foreach ($slicedBindings as $binding) {
                if (is_string($binding->row_id ?? null) && $binding->row_id !== '') {
                    $sliceRowIds[] = $binding->row_id;
                }
            }

            $this->observer?->phase('table_cells');
            $readResult = WorkbookProblemMapper::call(
                static fn (): array => $workbooks->readTable($resource->resourceId, $tableId, $columns, $sliceRowIds),
            );
            $this->observer?->phase('table_selector');
            $marker = WorkbookProblemMapper::marker($readResult['marker'] ?? null);
            $this->assertMarkerSatisfiesReceipt($requiredMarker, $marker);

            if ($marker->generation !== $catalogMarker->generation) {
                throw OfficeException::generationChanged();
            }
            if ($marker->position !== $catalogMarker->position) {
                if ($cursor !== null) {
                    throw OfficeException::cursorExpired();
                }
                $liveTable = $readResult['table'] ?? null;
                if (! $liveTable instanceof stdClass || ($liveTable->sheet_id ?? null) !== $sheetId) {
                    throw OfficeException::resourceUnavailable();
                }
                [$columnMap, $orderedBindings] = $this->resolveTableSlice($liveTable, $columns, $requestedRowIds);
                $slicedBindings = array_slice($orderedBindings, $offset, $effectiveLimit);
                // The first readTable fetched the catalog page. A row that entered that page
                // is not in those ranges; paint from a read of the rebound ids.
                $reboundRowIds = self::bindingRowIds($slicedBindings);
                if ($reboundRowIds !== $sliceRowIds) {
                    $this->observer?->phase('table_cells');
                    $readResult = WorkbookProblemMapper::call(
                        static fn (): array => $workbooks->readTable($resource->resourceId, $tableId, $columns, $reboundRowIds),
                    );
                    $this->observer?->phase('table_selector');
                    $marker = WorkbookProblemMapper::marker($readResult['marker'] ?? null);
                    $this->assertMarkerSatisfiesReceipt($requiredMarker, $marker);
                    if ($marker->generation !== $catalogMarker->generation) {
                        throw OfficeException::generationChanged();
                    }
                    $liveTable = $readResult['table'] ?? null;
                    if (! $liveTable instanceof stdClass || ($liveTable->sheet_id ?? null) !== $sheetId) {
                        throw OfficeException::resourceUnavailable();
                    }
                    [$columnMap, $orderedBindings] = $this->resolveTableSlice($liveTable, $columns, $requestedRowIds);
                    $slicedBindings = array_slice($orderedBindings, $offset, $effectiveLimit);
                    if (self::bindingRowIds($slicedBindings) !== $reboundRowIds) {
                        throw OfficeException::temporarilyUnavailable('Workbook changed while the table page was read.');
                    }
                }
            }
        }

        $this->observer?->phase('table_values');
        $cellGrid = WorkbookSnapshot::indexCellGrid($readResult['ranges'] ?? null);
        $nextOffset = $offset + count($slicedBindings);
        $hasMore = $nextOffset < count($orderedBindings);
        $nextCursor = $hasMore
            ? $this->encodeCursor($context, $resource->resourceId, $marker, $scopeHash, $nextOffset)
            : null;

        $rows = [];
        $resolvedRowIds = [];
        $rowValues = [];
        $rowContents = [];
        foreach ($slicedBindings as $binding) {
            if (! is_int($binding->row ?? null) || ! is_string($binding->row_id ?? null)) {
                continue;
            }
            $rowNum = $binding->row;
            $rowId = $binding->row_id;
            $values = new stdClass;
            $rowScalarMap = [];
            foreach ($columns as $colId) {
                $colNum = $columnMap[$colId];
                $cell = $cellGrid[$rowNum][$colNum] ?? null;
                $rawVal = $cell !== null ? ($cell->value ?? null) : null;
                $normalized = WorkbookProblemMapper::normalizeScalarCell($rawVal);
                $values->{$colId} = $normalized;
                $rowScalarMap[$colId] = $normalized;
                $rowContents[$rowId][$colId] = WorkbookSnapshot::cellContent($cell);
            }
            $rows[] = (object) [
                'row_id' => $rowId,
                'values' => $values,
            ];
            $resolvedRowIds[] = $rowId;
            $rowValues[$rowId] = $rowScalarMap;
        }

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'sheet_table',
                'sheet_id' => $sheetId,
                'table_id' => $tableId,
                'rows' => $rows,
            ],
            truncated: $hasMore,
            nextCursor: $nextCursor,
            selectorKind: 'sheet_table',
            schemaRevision: $resource->schemaRevision,
            completeScope: ! $hasMore && $cursor === null,
            selectorDependencies: [
                'sheet_id' => $sheetId,
                'table_id' => $tableId,
                'columns' => $columns,
                'filtered' => $requestedRowIds !== null,
                'row_ids' => $resolvedRowIds,
                'row_values' => $rowValues,
                'row_contents' => $rowContents,
                'schema_version' => $resource->schemaRevision,
            ],
        );
    }

    private function readRangeSlice(
        CallContext $context,
        ResourceEntry $resource,
        DriveWorkbookOperations $workbooks,
        stdClass $selector,
        ?int $limit,
        ?string $cursor,
        ?string $afterReceipt,
    ): ReadPage {
        if ($cursor !== null) {
            throw OfficeException::invalidInput('sheet_range does not support cursor pagination.');
        }

        $extraKeys = array_diff(array_keys(get_object_vars($selector)), ['kind', 'sheet_id', 'range', 'fields']);
        if ($extraKeys !== []) {
            throw OfficeException::invalidInput('Unsupported field in sheet_range selector.');
        }

        $sheetId = $selector->sheet_id ?? null;
        $range = $selector->range ?? null;
        if (! is_string($sheetId) || $sheetId === '' || strlen($sheetId) > 255
            || ! is_string($range) || strlen($range) < 2 || strlen($range) > 32) {
            throw OfficeException::invalidInput('sheet_range requires valid sheet_id and range.');
        }

        $bounds = self::parseRangeBounds($range);
        if ($bounds === null) {
            throw OfficeException::invalidInput('sheet_range.range must be a valid forward A1 range.');
        }
        [$firstRow, $firstColumn, $lastRow, $lastColumn] = $bounds;

        $fields = self::DEFAULT_RANGE_FIELDS;
        if (property_exists($selector, 'fields')) {
            if (! is_array($selector->fields) || ! array_is_list($selector->fields)
                || $selector->fields === [] || count($selector->fields) > count(self::RANGE_FIELDS)) {
                throw OfficeException::invalidInput('sheet_range.fields must be a non-empty list of 1 to 7 unique field names.');
            }
            $fields = [];
            foreach ($selector->fields as $field) {
                if (! is_string($field) || ! in_array($field, self::RANGE_FIELDS, true) || in_array($field, $fields, true)) {
                    throw OfficeException::invalidInput('sheet_range.fields contains invalid or duplicate field names.');
                }
                $fields[] = $field;
            }
        }

        if (! $this->isRangeReadEnabled() || ! $workbooks->supportsRangeRead()) {
            throw OfficeException::unsupportedContent('Range reading is not enabled for this workbook.');
        }

        $effectiveLimit = $limit ?? $this->defaultRowLimit();
        $rowCount = $lastRow - $firstRow + 1;
        $colCount = $lastColumn - $firstColumn + 1;
        $maxCells = $this->maxRangeCells();
        if ($rowCount > $effectiveLimit || $rowCount > intdiv($maxCells, $colCount)) {
            throw OfficeException::limitExceeded('Requested range exceeds row or cell limit; narrow range.');
        }

        $requiredMarker = $this->resolveAfterReceipt($context, $resource->resourceId, $workbooks, $afterReceipt);

        $ownerFields = array_values(array_unique([...$fields, 'calculated_position']));
        $readResult = WorkbookProblemMapper::call(
            static fn (): array => $workbooks->readMarkedRange(
                $resource->resourceId,
                $sheetId,
                $range,
                $maxCells,
                $ownerFields,
            ),
            unknownTargetCode: 'resource_unavailable',
        );

        $marker = WorkbookProblemMapper::marker($readResult['marker']);
        $this->assertMarkerSatisfiesReceipt($requiredMarker, $marker);

        $ranges = $readResult['ranges'];
        if (count($ranges) !== 1) {
            throw OfficeException::temporarilyUnavailable('Malformed range read response from workbook owner.');
        }

        $part = $ranges[0];
        $rawCells = $part->cells ?? null;
        if (($part->sheet_id ?? null) !== $sheetId || ($part->range ?? null) !== $range
            || ! is_array($rawCells) || ! array_is_list($rawCells) || count($rawCells) !== $rowCount * $colCount) {
            throw OfficeException::temporarilyUnavailable('Incomplete or mismatched range response from workbook owner.');
        }

        $cells = [];
        foreach ($rawCells as $index => $rawCell) {
            $expectedRow = $firstRow + intdiv($index, $colCount);
            $expectedCol = $firstColumn + ($index % $colCount);
            $expectedA1 = WorkbookProblemMapper::columnLetter($expectedCol).$expectedRow;

            $vars = match (true) {
                $rawCell instanceof stdClass => get_object_vars($rawCell),
                is_array($rawCell) => $rawCell,
                default => throw OfficeException::temporarilyUnavailable('Malformed range cell from workbook owner.'),
            };

            if (($vars['sheet_id'] ?? null) !== $sheetId
                || ($vars['a1'] ?? null) !== $expectedA1
                || ($vars['row'] ?? null) !== $expectedRow
                || ($vars['column'] ?? null) !== $expectedCol) {
                throw OfficeException::temporarilyUnavailable('Range cell coordinates do not match requested grid.');
            }
            $calculatedPosition = $vars['calculated_position'] ?? null;
            if ($calculatedPosition !== $marker->position) {
                throw OfficeException::temporarilyUnavailable('Range cell calculated_position mismatch.');
            }

            $cellOut = (object) [
                'sheet_id' => $sheetId,
                'a1' => $expectedA1,
                'row' => $expectedRow,
                'column' => $expectedCol,
            ];

            foreach ($fields as $field) {
                if (! array_key_exists($field, $vars)) {
                    throw OfficeException::temporarilyUnavailable("Missing field [{$field}] in range cell.");
                }
                $rawVal = $vars[$field];
                $cellOut->{$field} = match ($field) {
                    'value', 'literal' => self::normalizeRangeScalar($rawVal),
                    'formula' => $rawVal === null || (is_string($rawVal) && str_starts_with($rawVal, '='))
                        ? $rawVal
                        : throw OfficeException::temporarilyUnavailable('Malformed formula field in range cell.'),
                    'display_text' => is_string($rawVal)
                        ? $rawVal
                        : throw OfficeException::temporarilyUnavailable('Malformed display_text field in range cell.'),
                    'number_format', 'calc_error' => $rawVal === null || is_string($rawVal)
                        ? $rawVal
                        : throw OfficeException::temporarilyUnavailable("Malformed {$field} field in range cell."),
                    'calculated_position' => $calculatedPosition,
                };
            }

            $cells[] = $cellOut;
        }

        return new ReadPage(
            marker: $marker,
            data: (object) [
                'kind' => 'sheet_range',
                'sheet_id' => $sheetId,
                'range' => $range,
                'cells' => $cells,
            ],
            truncated: false,
            nextCursor: null,
            selectorKind: 'sheet_range',
            schemaRevision: $resource->schemaRevision,
            completeScope: true,
            selectorDependencies: [
                'sheet_id' => $sheetId,
                'range' => $range,
                'fields' => $fields,
                'schema_version' => $resource->schemaRevision,
            ],
        );
    }

    /** @return array{int, int, int, int}|null */
    private static function parseRangeBounds(string $range): ?array
    {
        if (preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})(?::([A-Z]{1,3})([1-9][0-9]{0,6}))?$/D', $range, $parts) !== 1) {
            return null;
        }

        $firstRow = (int) $parts[2];
        $firstColumn = self::columnNumber($parts[1]);
        $lastRow = (int) ($parts[4] ?? $parts[2]);
        $lastColumn = self::columnNumber($parts[3] ?? $parts[1]);

        if ($lastRow < $firstRow || $lastColumn < $firstColumn || $lastColumn > 18_278) {
            return null;
        }

        return [$firstRow, $firstColumn, $lastRow, $lastColumn];
    }

    private static function columnNumber(string $letters): int
    {
        $column = 0;
        foreach (str_split($letters) as $letter) {
            $column = $column * 26 + (ord($letter[0]) - 64);
        }

        return $column;
    }

    private static function normalizeRangeScalar(mixed $value): string|int|float|bool|null
    {
        if ($value !== null && ! is_scalar($value)) {
            throw OfficeException::temporarilyUnavailable('Non-scalar range cell value.');
        }
        if (is_float($value) && ! is_finite($value)) {
            throw OfficeException::temporarilyUnavailable('Non-finite numeric range cell value.');
        }

        return WorkbookProblemMapper::normalizeScalarCell($value);
    }

    private function isRangeReadEnabled(): bool
    {
        $val = $this->config->get('vaulter-ai-sheets.range_read.enabled', false);

        return in_array($val, [true, 1, '1'], true);
    }

    private function maxRangeCells(): int
    {
        $val = $this->config->get('vaulter-ai-sheets.range_read.max_cells', 100);

        return is_int($val) && $val > 0 && $val <= 10_000 ? $val : 100;
    }

    /**
     * @param  list<stdClass>  $bindings
     * @return list<string>
     */
    private static function bindingRowIds(array $bindings): array
    {
        $ids = [];
        foreach ($bindings as $binding) {
            if (is_string($binding->row_id ?? null) && $binding->row_id !== '') {
                $ids[] = $binding->row_id;
            }
        }

        return $ids;
    }

    private function resolveAfterReceipt(
        CallContext $context,
        string $resourceId,
        DriveWorkbookOperations $workbooks,
        ?string $afterReceipt,
    ): ?Marker {
        if ($afterReceipt === null) {
            return null;
        }

        $route = $this->routes->byReceipt($context, $resourceId, $afterReceipt);
        if ($route === null || $route->ownerKey !== SheetCommandOwner::KEY) {
            throw OfficeException::resourceUnavailable();
        }

        $outcome = WorkbookProblemMapper::call(
            static fn (): array => $workbooks->status($resourceId, SheetCommandOwner::ownerCommandIdFor($route->commandId)),
        );
        if (($outcome['state'] ?? null) !== 'committed' || ! isset($outcome['marker'])) {
            throw OfficeException::resourceUnavailable();
        }

        return WorkbookProblemMapper::marker($outcome['marker']);
    }

    private function assertMarkerSatisfiesReceipt(?Marker $required, Marker $actual): void
    {
        if ($required === null) {
            return;
        }

        if ($actual->generation > $required->generation) {
            throw OfficeException::generationChanged('Workbook generation moved after receipt.');
        }

        if ($actual->generation < $required->generation || $actual->position < $required->position) {
            throw new OfficeException(ErrorCode::CalculationPending, 'Workbook calculation has not reached receipt position yet.');
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>|null  $requestedRowIds
     * @return array{0: array<string, int>, 1: list<stdClass>}
     */
    private function resolveTableSlice(stdClass $table, array $columns, ?array $requestedRowIds): array
    {
        $columnMap = WorkbookSnapshot::columnMap($table);
        foreach ($columns as $colId) {
            if (! isset($columnMap[$colId])) {
                throw OfficeException::resourceUnavailable();
            }
        }

        // A narrow read needs only the requested bindings, ordered by their current position.
        $orderedBindings = WorkbookSnapshot::orderedRowBindings($table, $requestedRowIds);
        if ($requestedRowIds !== null && (count($orderedBindings) !== count($requestedRowIds)
            || array_diff($requestedRowIds, self::bindingRowIds($orderedBindings)) !== [])) {
            throw OfficeException::resourceUnavailable();
        }

        return [$columnMap, $orderedBindings];
    }

    private function defaultRowLimit(): int
    {
        $val = $this->config->get('vaulter-ai.limits.read_default_limit', 20);

        return is_int($val) && $val > 0 ? $val : 20;
    }

    private function encodeCursor(
        CallContext $context,
        string $resourceId,
        Marker $marker,
        string $scopeHash,
        int $offset,
    ): string {
        $ttl = $this->config->get('vaulter-ai.limits.read_token_ttl_seconds', 900);
        $ttlSeconds = is_int($ttl) && $ttl > 0 ? $ttl : 900;

        $payload = rtrim(strtr(base64_encode(json_encode([
            'v' => 1,
            'g' => $marker->generation,
            'p' => $marker->position,
            'o' => $offset,
            's' => $scopeHash,
            'exp' => $this->clock->now()->getTimestamp() + $ttlSeconds,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        $mac = rtrim(strtr(base64_encode($this->cipher->signMac(implode("\0", [
            'sheet-read-cursor-v1',
            $payload,
            $context->tenantId,
            $context->projectScope,
            $context->effectiveSubject,
            $resourceId,
        ]))), '+/', '-_'), '=');

        return $payload.'.'.$mac;
    }

    private function decodeCursor(
        CallContext $context,
        string $resourceId,
        Marker $marker,
        string $scopeHash,
        string $cursor,
        int $totalCount,
    ): int {
        $parts = explode('.', $cursor, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw OfficeException::cursorExpired();
        }

        [$payload, $encodedMac] = $parts;
        $message = implode("\0", [
            'sheet-read-cursor-v1',
            $payload,
            $context->tenantId,
            $context->projectScope,
            $context->effectiveSubject,
            $resourceId,
        ]);

        if (! $this->cipher->verifyMac($message, $encodedMac, base64Url: true)) {
            throw OfficeException::cursorExpired();
        }

        $pad = (4 - (strlen($payload) % 4)) % 4;
        $decoded = base64_decode(strtr($payload.str_repeat('=', $pad), '-_', '+/'), true);
        if ($decoded === false) {
            throw OfficeException::cursorExpired();
        }

        $data = json_decode($decoded, true);
        if (
            ! is_array($data)
            || ($data['g'] ?? null) !== $marker->generation
            || ($data['p'] ?? null) !== $marker->position
            || ! is_int($data['o'] ?? null)
            || $data['o'] < 0
            || $data['o'] > $totalCount
            || ! is_string($data['s'] ?? null)
            || ! hash_equals($data['s'], $scopeHash)
            || ! is_int($data['exp'] ?? null)
            || $data['exp'] <= $this->clock->now()->getTimestamp()
        ) {
            throw OfficeException::cursorExpired();
        }

        return $data['o'];
    }
}

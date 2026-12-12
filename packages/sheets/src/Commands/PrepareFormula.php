<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Sheets\Host\FormulaTargets;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Ai\Sheets\Host\WorkbookSnapshot;

/**
 * Prepares binary formula proposals bound to complete-scope sheet_table read tokens,
 * validating operand types, table scope rules, and sealing destination + input cell preconditions.
 */
final readonly class PrepareFormula
{
    public function __construct(
        private SheetDocumentAccess $access,
        private OfficeRegistry $registry,
        private HostPolicy $policy,
        private Clock $clock,
        private ConfigRepository $config,
    ) {}

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
        string $commandName,
        BinaryFormula $operation,
    ): PreparedPlan {
        $addition = $operation === BinaryFormula::Add;
        if (array_diff(array_keys(get_object_vars($arguments)), ['sheet_id', 'table_id', 'scope', 'destination_column_id', 'expression']) !== []) {
            throw OfficeException::invalidInput("Unexpected argument in {$commandName}.");
        }

        $sheetId = $arguments->sheet_id ?? null;
        $tableId = $arguments->table_id ?? null;
        $scope = $arguments->scope ?? null;
        $destColId = $arguments->destination_column_id ?? null;
        $expr = $arguments->expression ?? null;
        if (! is_string($sheetId) || $sheetId === '' || ! is_string($tableId) || $tableId === ''
            || ! is_string($scope) || ! in_array($scope, $addition ? ['fixed_members'] : ['fixed_members', 'current_rows'], true)
            || ! is_string($destColId) || $destColId === '' || ! $expr instanceof stdClass
            || array_diff(array_keys(get_object_vars($expr)), ['op', 'left_column_id', 'right_column_id']) !== []) {
            throw OfficeException::invalidInput("Invalid {$commandName} arguments.");
        }

        $op = $expr->op ?? null;
        $leftColId = $expr->left_column_id ?? null;
        $rightColId = $expr->right_column_id ?? null;
        if ($op !== $operation->value || ! is_string($leftColId) || $leftColId === '' || ! is_string($rightColId) || $rightColId === '') {
            throw OfficeException::invalidInput('Unsupported or invalid formula expression.');
        }
        if ($destColId === $leftColId || $destColId === $rightColId) {
            throw OfficeException::invalidInput('Destination column cannot overlap expression operands.');
        }

        if (! $token->completeScope || $token->selectorKind !== 'sheet_table') {
            throw OfficeException::preconditionFailed('Read the complete target table slice first.');
        }

        if (($token->dependencies['sheet_id'] ?? null) !== $sheetId
            || ($token->dependencies['table_id'] ?? null) !== $tableId) {
            throw OfficeException::preconditionFailed('Read token does not match requested sheet or table.');
        }

        if ($scope === 'current_rows' && ($token->dependencies['filtered'] ?? false) === true) {
            throw OfficeException::invalidInput('current_rows scope requires an unfiltered full-table read token without row_ids.');
        }

        if ($addition && ($token->dependencies['filtered'] ?? null) !== true) {
            throw OfficeException::invalidInput('Addition requires explicitly selected row_ids.');
        }

        $readColumns = $token->dependencies['columns'] ?? null;
        if (! is_array($readColumns) || ! in_array($leftColId, $readColumns, true) || ! in_array($rightColId, $readColumns, true)
            || ($addition && ! in_array($destColId, $readColumns, true))) {
            throw OfficeException::preconditionFailed($addition
                ? 'Both operands and the destination must be included in read_token.'
                : 'Both expression operand columns must be included in read_token.');
        }

        $rawRowIds = $token->dependencies['row_ids'] ?? null;
        if (! is_array($rawRowIds) || $rawRowIds === []) {
            throw OfficeException::preconditionFailed('Target rows are empty.');
        }
        /** @var list<string> $targetRowIds */
        $targetRowIds = [];
        foreach ($rawRowIds as $id) {
            if (! is_string($id) || $id === '') {
                throw OfficeException::preconditionFailed('Malformed row_id in read_token.');
            }
            $targetRowIds[] = $id;
        }

        if (count(array_unique($targetRowIds)) !== count($targetRowIds)) {
            throw OfficeException::invalidInput('Selected row_ids must be unique.');
        }

        $tokenContents = $token->dependencies['row_contents'] ?? null;
        if ($addition && ! is_array($tokenContents)) {
            throw OfficeException::preconditionFailed('Read the selected cells again to prepare addition.');
        }

        $maxTargetsVal = $this->config->get('vaulter-ai.limits.prepare_max_targets', 20);
        $maxTargets = is_int($maxTargetsVal) && $maxTargetsVal > 0 ? $maxTargetsVal : 20;
        if (count($targetRowIds) > $maxTargets) {
            throw OfficeException::limitExceeded('Target row count exceeds prepare_max_targets.');
        }

        $meta = $this->access->metadata($context, $resource);
        if (($resource->writeMode ?? 'snapshot') !== 'snapshot' || ($meta->writeMode ?? 'snapshot') !== 'snapshot') {
            throw OfficeException::unsupportedContent('Formula fills require snapshot mode.');
        }
        $protected = FormulaTargets::protectedRows($resource, $tableId, $targetRowIds);
        $approval = $this->policy->profile($context)->approval;
        if ($protected !== [] && $approval !== ApprovalMode::Human) {
            throw OfficeException::preconditionFailed('The selected batch includes protected rows.');
        }
        $workbooks = $this->access->workbooks($context, $resource);
        $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($resource->resourceId));
        $operandColumns = $addition ? array_values(array_unique([$leftColId, $rightColId, $destColId])) : [$leftColId, $rightColId];
        $prepared = WorkbookProblemMapper::call(
            static fn (): array => $addition
                ? $workbooks->prepareAddition($resource->resourceId, $tableId, $destColId, $leftColId, $rightColId)
                : $workbooks->prepareFormula($resource->resourceId, $tableId, $destColId, $leftColId, $rightColId, $scope),
            unknownTargetCode: 'precondition_failed',
        );
        $readResult = WorkbookProblemMapper::call(
            static fn (): array => $workbooks->readTable($resource->resourceId, $tableId, $operandColumns, $targetRowIds),
            unknownTargetCode: 'precondition_failed',
        );

        $liveMarker = WorkbookProblemMapper::marker($prepared['marker'] ?? null);
        $readMarker = WorkbookProblemMapper::marker($readResult['marker'] ?? null);
        if ($liveMarker->generation !== $token->marker->generation || $readMarker->generation !== $token->marker->generation) {
            throw OfficeException::generationChanged();
        }
        if ($resource->schemaRevision !== $token->schemaRevision) {
            throw OfficeException::schemaChanged();
        }
        if ($liveMarker->position < $token->marker->position || $readMarker->position < $token->marker->position) {
            throw new OfficeException(ErrorCode::CalculationPending);
        }
        if ($liveMarker->position !== $readMarker->position) {
            throw OfficeException::preconditionFailed('Workbook changed while preparing proposal.');
        }

        $catalogMarker = WorkbookProblemMapper::marker($catalog['marker'] ?? null);
        if ($catalogMarker->generation !== $readMarker->generation || $catalogMarker->position !== $readMarker->position) {
            throw OfficeException::preconditionFailed('Workbook changed while preparing proposal.');
        }

        $command = $prepared['command'] ?? null;
        if (! $command instanceof stdClass || ($command->sheet_id ?? null) !== $sheetId) {
            throw OfficeException::preconditionFailed('Table sheet mismatch.');
        }

        $rawRowIds = is_array($command->row_ids ?? null) ? $command->row_ids : [];
        $allExpected = is_array($command->expected_destination ?? null) ? $command->expected_destination : [];
        $allRowIds = [];
        foreach ($rawRowIds as $id) {
            if (! is_string($id) || $id === '') {
                throw OfficeException::temporarilyUnavailable('Malformed prepareFormula response.');
            }
            $allRowIds[] = $id;
        }
        if (! array_is_list($rawRowIds) || ! array_is_list($allExpected)
            || count(array_unique($allRowIds)) !== count($allRowIds) || count($allRowIds) !== count($allExpected)) {
            throw OfficeException::temporarilyUnavailable('Malformed prepareFormula response.');
        }

        if ($scope === 'current_rows') {
            $liveTableObj = $readResult['table'] ?? null;
            $orderedAll = $liveTableObj instanceof stdClass ? WorkbookSnapshot::orderedRowIds($liveTableObj) : [];
            if ($orderedAll !== $targetRowIds) {
                throw OfficeException::scopeChanged();
            }
        }

        $expectedByRow = [];
        foreach ($allRowIds as $idx => $rId) {
            $expectedByRow[$rId] = $allExpected[$idx];
        }

        $targetExpected = [];
        foreach ($targetRowIds as $rowId) {
            if (! array_key_exists($rowId, $expectedByRow)) {
                throw OfficeException::preconditionFailed("Target row [{$rowId}] no longer exists.");
            }
            $targetExpected[] = $expectedByRow[$rowId];
        }

        $table = $readResult['table'] ?? null;
        $workbook = $catalog['workbook'] ?? null;
        if (! $table instanceof stdClass || ! $workbook instanceof stdClass) {
            throw OfficeException::temporarilyUnavailable();
        }

        $colMap = WorkbookSnapshot::columnMap($table);
        $rowMap = WorkbookSnapshot::rowMap($table);
        if (! isset($colMap[$leftColId], $colMap[$rightColId], $colMap[$destColId])) {
            throw OfficeException::preconditionFailed('Target columns missing from table bindings.');
        }

        $leftCol = $colMap[$leftColId];
        $rightCol = $colMap[$rightColId];
        $destCol = $colMap[$destColId];
        $cellGrid = WorkbookSnapshot::indexCellGrid($readResult['ranges'] ?? null);
        $rawCellData = WorkbookSnapshot::sheetCellData($workbook, $sheetId);

        $tokenRowValues = is_array($token->dependencies['row_values'] ?? null) ? $token->dependencies['row_values'] : [];

        $expectedInputs = [];
        $expectedValues = [];
        foreach ($targetRowIds as $index => $rowId) {
            if (! isset($rowMap[$rowId])) {
                throw OfficeException::preconditionFailed("Target row [{$rowId}] missing from table.");
            }
            $rowNum = $rowMap[$rowId];
            $leftCell = $cellGrid[$rowNum][$leftCol] ?? null;
            $rightCell = $cellGrid[$rowNum][$rightCol] ?? null;
            $leftRaw = WorkbookSnapshot::rawCell($rawCellData, $rowNum, $leftCol);
            $rightRaw = WorkbookSnapshot::rawCell($rawCellData, $rowNum, $rightCol);
            $destRaw = WorkbookSnapshot::rawCell($rawCellData, $rowNum, $destCol);

            if ($addition || is_array($tokenContents)) {
                $readContents = $tokenContents[$rowId] ?? null;
                $leftContent = WorkbookSnapshot::cellContent($leftCell);
                $rightContent = WorkbookSnapshot::cellContent($rightCell);
                $destination = $targetExpected[$index];
                $destination = $destination instanceof stdClass ? get_object_vars($destination) : null;
                if (isset($destination['number'])) {
                    $destination['number'] = WorkbookProblemMapper::normalizeNumericValue($destination['number']);
                }
                foreach ([
                    [$leftColId, $leftContent],
                    [$rightColId, $rightContent],
                    ...(in_array($destColId, $readColumns, true) ? [[$destColId, $destination]] : []),
                ] as [$columnId, $content]) {
                    if (! is_array($readContents) || ! array_key_exists($columnId, $readContents)) {
                        throw OfficeException::preconditionFailed('Selected cell content changed since read.');
                    }
                    $readContent = $readContents[$columnId];
                    if (is_array($readContent) && isset($readContent['number'])) {
                        $readContent['number'] = WorkbookProblemMapper::normalizeNumericValue($readContent['number']);
                    }
                    if ($readContent !== $content) {
                        throw OfficeException::preconditionFailed('Selected cell content changed since read.');
                    }
                }
                if ($addition && ((! isset($leftContent['formula']) && ! isset($leftContent['number']))
                    || (! isset($rightContent['formula']) && ! isset($rightContent['number'])))) {
                    throw OfficeException::unsupportedContent('Addition operands must contain a numeric literal or formula.');
                }
            }

            $this->assertSupportedRawCell($leftRaw);
            $this->assertSupportedRawCell($rightRaw);
            $this->assertSupportedRawCell($destRaw);

            $leftVal = $leftCell !== null ? ($leftCell->value ?? null) : null;
            $rightVal = $rightCell !== null ? ($rightCell->value ?? null) : null;
            $leftNum = WorkbookProblemMapper::normalizeNumericValue($leftVal);
            $rightNum = WorkbookProblemMapper::normalizeNumericValue($rightVal);
            if ($leftNum === null || $rightNum === null) {
                throw OfficeException::unsupportedContent('Formula operand cell must evaluate to a finite number.');
            }

            $result = $operation->expected($leftNum, $rightNum);
            if (! is_finite($result)) {
                throw OfficeException::unsupportedContent('Formula result must be finite.');
            }
            $expectedValues[] = $result;

            $readRow = $tokenRowValues[$rowId] ?? null;
            if (is_array($readRow)) {
                foreach ([[$leftColId, $leftNum], [$rightColId, $rightNum]] as [$colId, $liveNum]) {
                    if (array_key_exists($colId, $readRow)) {
                        $readNum = WorkbookProblemMapper::normalizeNumericValue($readRow[$colId]);
                        if ($readNum === null || abs((float) $readNum - (float) $liveNum) > 1e-9) {
                            throw OfficeException::preconditionFailed('Formula operand cell changed since read.');
                        }
                    }
                }
            }

            $expectedInputs[$rowId] = [
                'left' => $this->cellFingerprint($this->readFormula($leftCell), $leftNum),
                'right' => $this->cellFingerprint($this->readFormula($rightCell), $rightNum),
            ];
        }

        if ($addition) {
            FormulaSum::of($expectedValues);
        }

        $writeMode = $resource->writeMode ?? 'snapshot';
        $owner = $this->registry->ownerFor($commandName, $writeMode) ?? throw OfficeException::unsupportedContent();

        $leftLetter = WorkbookProblemMapper::columnLetter($leftCol);
        $rightLetter = WorkbookProblemMapper::columnLetter($rightCol);
        $destLetter = WorkbookProblemMapper::columnLetter($destCol);

        $ttl = $this->config->get('vaulter-ai.limits.proposal_ttl_seconds', 3600);
        $expires = $this->clock->now()->modify('+'.(is_int($ttl) && $ttl > 0 ? $ttl : 3600).' seconds');

        $count = count($targetRowIds);
        $symbol = $operation->symbol();
        $summary = $scope === 'fixed_members'
            ? "Записать формулы ({$destLetter} = {$leftLetter} {$symbol} {$rightLetter}) в {$count} выбранные строки"
            : "Записать формулы ({$destLetter} = {$leftLetter} {$symbol} {$rightLetter}) во все {$count} строк";

        $addresses = array_map(static fn (string $id): string => $destLetter.$rowMap[$id], $targetRowIds);
        $summary .= ' ('.implode(', ', $addresses).')';
        if ($protected !== []) {
            $summary = 'Запись заблокирована. Защищено строк в выборе — '.count($protected).' из '.$count.'.';
        }

        return new PreparedPlan(
            proposalId: (string) Str::uuid7(),
            command: $commandName,
            resourceId: $resource->resourceId,
            base: $token->marker,
            approval: $approval,
            summary: $summary,
            targets: $targetRowIds,
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                ...($addition ? ['op' => $operation->value] : []),
                'schema' => (int) $resource->schemaRevision,
                'write_mode' => $writeMode,
                'sheet_id' => $sheetId,
                'table_id' => $tableId,
                'scope' => $scope,
                'row_ids' => $targetRowIds,
                'protected_row_ids' => $protected,
                'prepared_position' => $readMarker->position,
                'prepared_rows' => array_map(static fn (string $id): int => $rowMap[$id], $targetRowIds),
                'destination_column_id' => $destColId,
                'left_column_id' => $leftColId,
                'right_column_id' => $rightColId,
                'left_column_letter' => $leftLetter,
                'right_column_letter' => $rightLetter,
                'destination_column_letter' => $destLetter,
                'expected_destination' => array_map(
                    static fn (mixed $item): ?array => $item instanceof stdClass ? get_object_vars($item) : null,
                    $targetExpected,
                ),
                'expected_inputs' => $expectedInputs,
            ],
        );
    }

    private function assertSupportedRawCell(?stdClass $cell): void
    {
        if ($cell === null) {
            return;
        }
        if (property_exists($cell, 'p') && $cell->p !== null) {
            throw OfficeException::unsupportedContent('Rich text cell content is not supported for formula operations.');
        }
        if (property_exists($cell, 'f') && is_string($cell->f) && is_string($cell->v ?? null) && str_starts_with($cell->v, '#')) {
            throw OfficeException::unsupportedContent('Formula error cell is not supported.');
        }
    }

    private function readFormula(mixed $cell): ?string
    {
        if (! $cell instanceof stdClass) {
            return null;
        }
        $formula = $cell->formula ?? null;

        return is_string($formula) && $formula !== '' ? $formula : null;
    }

    /** @return array{formula: ?string, number: int|float} */
    private function cellFingerprint(?string $formula, int|float $numericValue): array
    {
        return [
            'formula' => $formula,
            'number' => $numericValue,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Writing;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use stdClass;
use Throwable;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\ConditionalGuardedCommandOwner;
use Vaulter\Ai\Core\Contracts\SheetVerificationEvidence;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Sheets\Commands\BinaryFormula;
use Vaulter\Ai\Sheets\Commands\FillFormula;
use Vaulter\Ai\Sheets\Commands\FillFormulaAddition;
use Vaulter\Ai\Sheets\Commands\FormulaSum;
use Vaulter\Ai\Sheets\Host\DriveWorkbookOperations;
use Vaulter\Ai\Sheets\Host\FormulaTargets;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Ai\Sheets\Host\WorkbookSnapshot;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;

/**
 * Spreadsheet command owner delegating formula writes, status recovery, and receipt evidence
 * strictly through Vaulter Sheets' WorkbookOperations #[Api] boundary.
 */
final readonly class SheetCommandOwner implements ConditionalGuardedCommandOwner, SheetVerificationEvidence
{
    public const string KEY = 'sheets.workbook@1';

    public function __construct(
        private SheetDocumentAccess $access,
        private OwnerRoutes $routes,
        private Proposals $proposals,
        private Clock $clock,
        private ?OfficeDatabase $db = null,
    ) {}

    public function supportsGuardedCommit(): bool
    {
        return $this->db !== null;
    }

    private function usesGuardedCommands(DriveWorkbookOperations $workbooks): bool
    {
        return $this->supportsGuardedCommit() && $workbooks->supportsGuarded();
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function supports(string $command, ?string $writeMode = null): bool
    {
        return in_array($command, [FillFormula::COMMAND, FillFormulaAddition::COMMAND], true) && ($writeMode === null || $writeMode === 'snapshot');
    }

    public static function ownerCommandIdFor(string $wireCommandId): string
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $wireCommandId) === 1) {
            return $wireCommandId;
        }

        return 'ai-'.hash('sha256', $wireCommandId);
    }

    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
    {
        return $this->executeCommit($scope, $plan, guard: null, requireGuarded: false);
    }

    /** @param Closure(): void $assertCanCommit */
    public function commitGuarded(CommandScope $scope, PreparedPlan $plan, Closure $assertCanCommit): CommandOutcome
    {
        return $this->executeCommit($scope, $plan, guard: $assertCanCommit, requireGuarded: true);
    }

    /** @param (Closure(): void)|null $guard */
    private function executeCommit(CommandScope $scope, PreparedPlan $plan, ?Closure $guard, bool $requireGuarded): CommandOutcome
    {
        $resource = $this->access->resource($scope->context, $scope->resourceId, 'edit');
        $conditions = $plan->preconditions;
        if ($conditions === []) {
            return new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::PreconditionFailed);
        }

        $workbooks = $this->access->workbooks($scope->context, $resource);
        $ownerCommandId = self::ownerCommandIdFor($scope->commandId);
        $useGuarded = $this->usesGuardedCommands($workbooks);
        if ($requireGuarded && ! $useGuarded) {
            throw OfficeException::unsupportedContent('The configured workbook port does not support guarded commits.');
        }

        $wbCommand = $this->buildWorkbookCommand($ownerCommandId, $plan, $conditions);
        $alreadyRecorded = $this->findRecordedOutcome($scope->resourceId, $workbooks, $ownerCommandId, $useGuarded ? $wbCommand->fingerprint() : null, useGuarded: $useGuarded);
        if ($alreadyRecorded === null) {
            if (new DateTimeImmutable($plan->expiresAt) <= $this->clock->now()) {
                return new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::ProposalExpired);
            }
            if (($conditions['schema'] ?? null) !== (int) $resource->schemaRevision) {
                return new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::SchemaChanged);
            }
        }

        $needsPreflight = $alreadyRecorded === null || ($alreadyRecorded['state'] ?? null) === 'running';
        if ($needsPreflight) {
            $metadata = $this->access->metadata($scope->context, $resource);
            if (($conditions['write_mode'] ?? 'snapshot') !== 'snapshot') {
                return new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::PreconditionFailed);
            }
            if (($resource->writeMode ?? 'snapshot') !== 'snapshot' || ($metadata->writeMode ?? 'snapshot') !== 'snapshot') {
                return new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::UnsupportedContent);
            }
            $rows = $this->requireConditionStringList($conditions, 'row_ids');
            $table = $this->requireConditionString($conditions, 'table_id');
            if ($rows !== $plan->targets || count(array_unique($rows)) !== count($rows)
                || ($conditions['protected_row_ids'] ?? []) !== [] || FormulaTargets::protectedRows($resource, $table, $rows) !== []) {
                return new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::PreconditionFailed);
            }

            $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($scope->resourceId));
            if (($plan->command === FillFormulaAddition::COMMAND && ! $workbooks->supportsAddition())
                || ! is_array($catalog['commands'] ?? null) || ! in_array('fill_formula', $catalog['commands'], true)) {
                throw OfficeException::unsupportedContent();
            }
            $liveMarker = WorkbookProblemMapper::marker($catalog['marker'] ?? null);
            if ($liveMarker->generation === $plan->base->generation && $liveMarker->position < $plan->base->position) {
                throw new OfficeException(ErrorCode::CalculationPending);
            }
        }

        try {
            $effectiveGuard = $guard ?? static function (): void {};
            $outcome = $useGuarded
                ? $workbooks->commitGuarded(
                    $scope->resourceId,
                    $wbCommand,
                    ($this->db ?? throw OfficeException::unsupportedContent('Missing OfficeDatabase for guarded commit.'))->connection(),
                    static function (Connection $_connection, WorkbookMarker $_marker) use ($effectiveGuard): bool {
                        // Do not swallow Core OfficeExceptions: transient lease/store failures must abort rather than veto.
                        $effectiveGuard();

                        return true;
                    },
                )
                : $workbooks->commit($scope->resourceId, $wbCommand);
        } catch (OfficeException $e) {
            throw $e;
        } catch (WorkbookProblem $problem) {
            if ($problem->problem === 'calculation_pending') {
                throw WorkbookProblemMapper::toOfficeException($problem);
            }
            if ($problem->status >= 500) {
                throw OfficeException::temporarilyUnavailable($problem->problem);
            }

            throw WorkbookProblemMapper::toOfficeException($problem, 'precondition_failed');
        } catch (Throwable $e) {
            throw WorkbookProblemMapper::call(static function () use ($e): never {
                throw $e;
            }, 'precondition_failed');
        }

        return $this->mapOwnerOutcome($scope->commandId, $outcome);
    }

    public function status(CommandScope $scope): CommandOutcome
    {
        $resource = $this->access->resource($scope->context, $scope->resourceId);
        $workbooks = $this->access->workbooks($scope->context, $resource);
        $ownerCommandId = self::ownerCommandIdFor($scope->commandId);
        $useGuarded = $this->usesGuardedCommands($workbooks);
        $expectedFingerprint = $useGuarded ? $this->expectedFingerprintForScope($scope, $ownerCommandId) : null;

        try {
            $outcome = $useGuarded
                ? $workbooks->guardedStatus($scope->resourceId, $ownerCommandId, $expectedFingerprint)
                : $workbooks->status($scope->resourceId, $ownerCommandId);
        } catch (WorkbookProblem $problem) {
            if ($problem->problem === 'resource_unavailable') {
                // The workbook owner exposes committed receipts to viewers; an unstarted command still needs edit.
                if (! $this->access->canEdit($scope->context, $scope->resourceId)) {
                    throw OfficeException::resourceUnavailable();
                }

                return new CommandOutcome($scope->commandId, 'running');
            }

            throw WorkbookProblemMapper::toOfficeException($problem);
        }

        if (($outcome['command_id'] ?? null) !== $ownerCommandId) {
            throw OfficeException::temporarilyUnavailable('Workbook owner returned a different command ID.');
        }

        if ($useGuarded && ($outcome['state'] ?? null) === 'committed' && $expectedFingerprint === null) {
            // Never settle an unbound receipt without a verified WorkbookCommand fingerprint.
            return new CommandOutcome($scope->commandId, 'running');
        }

        return $this->mapOwnerOutcome($scope->commandId, $outcome);
    }

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
    {
        $resource = $this->access->resource($context, $resourceId);
        $workbooks = $this->access->workbooks($context, $resource);
        $evidence = $this->loadReceiptEvidence($context, $resourceId, $receiptId, $workbooks);

        if ($mode === 'at_commit') {
            $computed = $this->evaluateAtCommit($evidence);

            return (object) [
                'receipt_id' => $receiptId,
                'mode' => 'at_commit',
                'outcome' => $computed['passed'] ? 'passed' : 'failed',
                'marker' => $evidence['receipt_marker']->toStdClass(),
                'checks' => $this->formatChecks(
                    $computed['row_ids'],
                    $computed['row_ids_passed'],
                    $computed['formulas'],
                    $computed['formulas_passed'],
                    $computed['values'],
                    $computed['values_passed'],
                    $evidence['receipt_marker'],
                    $computed['sum'],
                    $computed['sum_passed'],
                ),
            ];
        }

        $current = $this->evaluateCurrent($resourceId, $workbooks, $evidence);

        return (object) [
            'receipt_id' => $receiptId,
            'mode' => 'current',
            'outcome' => $current['passed'] ? 'passed' : 'failed',
            'marker' => $current['marker']->toStdClass(),
            'checks' => $this->formatChecks(
                $current['row_ids'],
                $current['row_ids_passed'],
                $current['formulas'],
                $current['formulas_passed'],
                $current['values'],
                $current['values_passed'],
                $current['marker'],
                $current['sum'],
                $current['sum_passed'],
            ),
        ];
    }

    public function expectedSheetChecks(
        CallContext $context,
        string $resourceId,
        string $receiptId,
        Marker $receiptMarker,
        Marker $verifyMarker,
        string $mode,
    ): array {
        $resource = $this->access->resource($context, $resourceId);
        $workbooks = $this->access->workbooks($context, $resource);
        $evidence = $this->loadReceiptEvidence($context, $resourceId, $receiptId, $workbooks);

        if ($mode === 'at_commit') {
            $computed = $this->evaluateAtCommit($evidence);
            if (! $computed['passed']) {
                throw OfficeException::temporarilyUnavailable('Committed formula evidence failed integrity validation.');
            }

            return [
                'row_ids' => $computed['row_ids'],
                'formulas' => $computed['formulas'],
                'calculated_values' => $computed['expected_values'],
                'calculated_at' => [
                    'generation' => $evidence['receipt_marker']->generation,
                    'position' => $evidence['receipt_marker']->position,
                ],
                'sum' => $computed['expected_sum'],
            ];
        }

        $current = $this->evaluateCurrent($resourceId, $workbooks, $evidence);
        if (! $current['passed']
            || $current['marker']->generation !== $verifyMarker->generation
            || $current['marker']->position !== $verifyMarker->position) {
            throw OfficeException::temporarilyUnavailable('Current workbook state failed formula verification.');
        }

        return [
            'row_ids' => $current['row_ids'],
            'formulas' => $current['expected_formulas'],
            'calculated_values' => $current['expected_values'],
            'calculated_at' => [
                'generation' => $current['marker']->generation,
                'position' => $current['marker']->position,
            ],
            'sum' => $current['expected_sum'],
        ];
    }

    /** @param array<string, mixed> $conditions */
    private function buildWorkbookCommand(string $ownerCommandId, PreparedPlan $plan, array $conditions): WorkbookCommand
    {
        $op = BinaryFormula::fromPlan($plan->command, $conditions['op'] ?? null);
        $sheetId = $this->requireConditionString($conditions, 'sheet_id');
        $tableId = $this->requireConditionString($conditions, 'table_id');
        $scope = $this->requireConditionString($conditions, 'scope');
        $destColId = $this->requireConditionString($conditions, 'destination_column_id');
        $leftColId = $this->requireConditionString($conditions, 'left_column_id');
        $rightColId = $this->requireConditionString($conditions, 'right_column_id');
        $rowIds = $this->requireConditionStringList($conditions, 'row_ids');

        if (! in_array($scope, ['fixed_members', 'current_rows'], true)) {
            throw OfficeException::preconditionFailed('Unknown formula scope.');
        }
        if ($op === BinaryFormula::Add && $scope !== 'fixed_members') {
            throw OfficeException::preconditionFailed('Sealed addition requires fixed_members scope.');
        }

        $rawExpected = $conditions['expected_destination'] ?? null;
        if (! is_array($rawExpected) || count($rawExpected) !== count($rowIds)) {
            throw OfficeException::preconditionFailed('Malformed sealed destination preconditions.');
        }
        $expectedDest = array_map(
            WorkbookProblemMapper::cellExpectationObject(...),
            array_values($rawExpected),
        );

        $rawInputs = $conditions['expected_inputs'] ?? null;
        if (! is_array($rawInputs)) {
            throw OfficeException::preconditionFailed('Malformed sealed input preconditions.');
        }
        $positional = $op === BinaryFormula::Subtract
            || in_array($leftColId, ['left', 'right'], true) || in_array($rightColId, ['left', 'right'], true);
        $expectedInputs = [];
        foreach ($rowIds as $rowId) {
            $rowInputs = $rawInputs[$rowId] ?? null;
            if (! is_array($rowInputs)) {
                throw OfficeException::preconditionFailed('Malformed sealed input preconditions.');
            }
            $expectedInputs[] = (object) [
                ($positional ? 'left' : $leftColId) => $this->buildOperandExpectation($rowInputs['left'] ?? null),
                ($positional ? 'right' : $rightColId) => $this->buildOperandExpectation($rowInputs['right'] ?? null),
            ];
        }

        try {
            return new WorkbookCommand(
                id: $ownerCommandId,
                policy: 'revalidate_by_id',
                generation: $plan->base->generation,
                ifMatch: null,
                commands: [
                    (object) [
                        'kind' => 'fill_formula',
                        'sheet_id' => $sheetId,
                        'table_id' => $tableId,
                        'scope' => $scope,
                        'row_ids' => $rowIds,
                        'destination_column_id' => $destColId,
                        'expression' => (object) [
                            'op' => $op->value,
                            'left_column_id' => $leftColId,
                            'right_column_id' => $rightColId,
                        ],
                        'expected_destination' => $expectedDest,
                        'expected_inputs' => $expectedInputs,
                    ],
                ],
            );
        } catch (WorkbookProblem $problem) {
            throw WorkbookProblemMapper::toOfficeException($problem, 'precondition_failed');
        }
    }

    private function buildOperandExpectation(mixed $side): stdClass
    {
        if (! is_array($side)) {
            throw OfficeException::preconditionFailed('Malformed sealed operand expectation.');
        }
        $num = WorkbookProblemMapper::normalizeNumericValue($side['number'] ?? null);
        $formula = $side['formula'] ?? null;
        if ($num === null || ($formula !== null && (! is_string($formula) || ! str_starts_with($formula, '=')))) {
            throw OfficeException::preconditionFailed('Malformed sealed operand expectation.');
        }
        $content = $formula !== null ? (object) ['formula' => $formula] : (object) ['number' => $num];

        return (object) [
            'content' => $content,
            'value' => $num,
        ];
    }

    /** @return array<mixed>|null */
    private function findRecordedOutcome(
        string $resourceId,
        DriveWorkbookOperations $workbooks,
        string $ownerCommandId,
        ?string $fingerprint = null,
        bool $useGuarded = false,
    ): ?array {
        try {
            return $useGuarded
                ? $workbooks->guardedStatus($resourceId, $ownerCommandId, $fingerprint)
                : $workbooks->status($resourceId, $ownerCommandId);
        } catch (WorkbookProblem $problem) {
            if ($problem->problem === 'resource_unavailable') {
                return null;
            }
            throw WorkbookProblemMapper::toOfficeException($problem);
        }
    }

    private function expectedFingerprintForScope(CommandScope $scope, string $ownerCommandId): ?string
    {
        $route = $this->routes->find($scope);
        if ($route === null || $route->ownerKey !== self::KEY) {
            return null;
        }
        $proposal = $this->proposals->find($scope->context, $scope->resourceId, $route->proposalId);
        if ($proposal === null || ! $proposal->hasPayload || $proposal->plan->preconditions === []) {
            return null;
        }

        return $this->buildWorkbookCommand($ownerCommandId, $proposal->plan, $proposal->plan->preconditions)->fingerprint();
    }

    /** @param array<mixed> $outcome */
    private function mapOwnerOutcome(string $wireCommandId, array $outcome): CommandOutcome
    {
        $state = $outcome['state'] ?? null;
        if ($state === 'committed') {
            $receiptId = $outcome['receipt_id'] ?? null;
            if (! is_string($receiptId) || $receiptId === '') {
                throw OfficeException::temporarilyUnavailable('Missing committed receipt_id from workbook owner.');
            }
            $marker = WorkbookProblemMapper::marker($outcome['marker'] ?? null);

            return new CommandOutcome($wireCommandId, 'committed', $receiptId, $marker);
        }

        if ($state === 'rejected') {
            $err = $outcome['error'] ?? null;
            $codeRaw = is_array($err) ? ($err['code'] ?? null) : (is_object($err) ? ($err->code ?? null) : null);
            $mapped = is_string($codeRaw)
                ? WorkbookProblemMapper::mapErrorCode($codeRaw, 'precondition_failed')
                : ErrorCode::PreconditionFailed;

            return new CommandOutcome($wireCommandId, 'rejected', reason: $mapped);
        }

        return new CommandOutcome($wireCommandId, 'running');
    }

    /**
     * @return array{
     *     op: BinaryFormula,
     *     bound_rows: list<array{row: int, left: string, right: string}>,
     *     receipt_marker: Marker,
     *     sheet_id: string,
     *     table_id: string,
     *     row_ids: list<string>,
     *     left_col_id: string,
     *     right_col_id: string,
     *     dest_col_id: string,
     *     left_letter: string,
     *     right_letter: string,
     *     expected_inputs: array<mixed>,
     *     written_cells: list<stdClass>,
     * }
     */
    private function loadReceiptEvidence(
        CallContext $context,
        string $resourceId,
        string $receiptId,
        DriveWorkbookOperations $workbooks,
    ): array {
        $route = $this->routes->byReceipt($context, $resourceId, $receiptId);
        if ($route === null || $route->ownerKey !== self::KEY) {
            throw OfficeException::resourceUnavailable();
        }

        $proposal = $this->proposals->find($context, $resourceId, $route->proposalId);
        if ($proposal === null || ! $proposal->hasPayload) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }

        $conditions = $proposal->plan->preconditions;
        $op = BinaryFormula::fromPlan($proposal->plan->command, $conditions['op'] ?? null);
        $sheetId = $this->requireConditionString($conditions, 'sheet_id');
        $tableId = $this->requireConditionString($conditions, 'table_id');
        $rowIds = $this->requireConditionStringList($conditions, 'row_ids');
        $leftColId = $this->requireConditionString($conditions, 'left_column_id');
        $rightColId = $this->requireConditionString($conditions, 'right_column_id');
        $destColId = $this->requireConditionString($conditions, 'destination_column_id');
        $leftLetter = $this->requireConditionString($conditions, 'left_column_letter');
        $rightLetter = $this->requireConditionString($conditions, 'right_column_letter');
        $expectedInputs = is_array($conditions['expected_inputs'] ?? null) ? $conditions['expected_inputs'] : [];

        $ownerCommandId = self::ownerCommandIdFor($route->commandId);
        $rawOutcome = WorkbookProblemMapper::call(
            static fn (): array => $workbooks->verify($resourceId, $ownerCommandId),
        );
        if (($rawOutcome['receipt_id'] ?? null) !== $receiptId) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }

        $receiptMarker = WorkbookProblemMapper::marker($rawOutcome['marker'] ?? null);
        $checksRaw = $rawOutcome['checks'] ?? null;
        $cellsRaw = is_object($checksRaw) ? ($checksRaw->cells ?? null) : (is_array($checksRaw) ? ($checksRaw['cells'] ?? null) : null);
        if (! is_array($cellsRaw)) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }

        /** @var list<stdClass> $writtenCells */
        $writtenCells = [];
        foreach ($cellsRaw as $rawCell) {
            if ($rawCell instanceof stdClass) {
                $writtenCells[] = $rawCell;
            } elseif (is_array($rawCell)) {
                $writtenCells[] = (object) $rawCell;
            }
        }

        $boundRows = [];
        if ($op === BinaryFormula::Add) {
            $bindings = is_object($checksRaw) ? ($checksRaw->formula_bindings ?? null)
                : (is_array($checksRaw) ? ($checksRaw['formula_bindings'] ?? null) : null);
            $bindings = is_array($bindings) || $bindings instanceof stdClass ? (object) $bindings : null;
            if (($rawOutcome['command_id'] ?? null) !== $ownerCommandId || ($rawOutcome['state'] ?? null) !== 'committed'
                || $bindings === null || ($bindings->sheet_id ?? null) !== $sheetId || ($bindings->table_id ?? null) !== $tableId
                || ($bindings->left_column_id ?? null) !== $leftColId || ($bindings->right_column_id ?? null) !== $rightColId
                || ($bindings->destination_column_id ?? null) !== $destColId
                || ! is_array($bindings->rows ?? null) || count($bindings->rows) !== count($rowIds)
                || count($cellsRaw) !== count($rowIds) || count($writtenCells) !== count($rowIds)) {
                throw new OfficeException(ErrorCode::EvidenceUnavailable);
            }
            foreach ($rowIds as $index => $rowId) {
                $binding = $bindings->rows[$index] ?? null;
                $binding = is_array($binding) || $binding instanceof stdClass ? (object) $binding : null;
                $cell = $writtenCells[$index];
                $row = $binding->row ?? null;
                $left = $binding->left_column ?? null;
                $right = $binding->right_column ?? null;
                $destination = $binding->destination_column ?? null;
                if (($binding->row_id ?? null) !== $rowId || ! is_int($row) || $row < 1
                    || ! is_int($left) || $left < 1 || ! is_int($right) || $right < 1
                    || ! is_int($destination) || $destination < 1
                    || ($cell->sheet_id ?? null) !== $sheetId || ($cell->row ?? null) !== $row
                    || ($cell->column ?? null) !== $destination
                    || ($cell->a1 ?? null) !== WorkbookProblemMapper::columnLetter($destination).$row) {
                    throw new OfficeException(ErrorCode::EvidenceUnavailable);
                }
                $boundRows[] = [
                    'row' => $row,
                    'left' => WorkbookProblemMapper::columnLetter($left),
                    'right' => WorkbookProblemMapper::columnLetter($right),
                ];
            }
        }

        return [
            'op' => $op,
            'bound_rows' => $boundRows,
            'receipt_marker' => $receiptMarker,
            'sheet_id' => $sheetId,
            'table_id' => $tableId,
            'row_ids' => $rowIds,
            'left_col_id' => $leftColId,
            'right_col_id' => $rightColId,
            'dest_col_id' => $destColId,
            'left_letter' => $leftLetter,
            'right_letter' => $rightLetter,
            'expected_inputs' => $expectedInputs,
            'written_cells' => $writtenCells,
        ];
    }

    /**
     * @param  array{
     *     op: BinaryFormula,
     *     bound_rows: list<array{row: int, left: string, right: string}>,
     *     receipt_marker: Marker,
     *     sheet_id: string,
     *     table_id: string,
     *     row_ids: list<string>,
     *     left_col_id: string,
     *     right_col_id: string,
     *     dest_col_id: string,
     *     left_letter: string,
     *     right_letter: string,
     *     expected_inputs: array<mixed>,
     *     written_cells: list<stdClass>,
     * }  $evidence
     * @return array{
     *     passed: bool,
     *     row_ids: list<string>,
     *     row_ids_passed: bool,
     *     formulas: list<string>,
     *     formulas_passed: bool,
     *     values: list<string|int|float|bool|null>,
     *     expected_values: list<int|float>,
     *     values_passed: bool,
     *     sum: int|float,
     *     expected_sum: int|float,
     *     sum_passed: bool,
     * }
     */
    private function evaluateAtCommit(array $evidence): array
    {
        $rowIds = $evidence['row_ids'];
        $cells = $evidence['written_cells'];
        $leftLetter = $evidence['left_letter'];
        $rightLetter = $evidence['right_letter'];
        $expectedInputs = $evidence['expected_inputs'];
        $op = $evidence['op'];
        $symbol = $op->symbol();

        $rowIdsPassed = count($cells) === count($rowIds) && $rowIds !== [];
        $formulas = [];
        $formulasPassed = $rowIdsPassed;
        $values = [];
        $expectedValues = [];
        $valuesPassed = $rowIdsPassed;
        $previousRow = 0;

        foreach ($rowIds as $index => $rowId) {
            $cell = $cells[$index] ?? null;
            if (! $cell instanceof stdClass || ! is_int($cell->row ?? null) || ($op === BinaryFormula::Subtract && $cell->row <= $previousRow)) {
                $rowIdsPassed = false;
                $formulasPassed = false;
                $valuesPassed = false;
                $formulas[] = '(missing)';
                $values[] = null;

                continue;
            }
            $previousRow = $cell->row;
            $bound = $evidence['bound_rows'][$index] ?? null;
            $row = $bound['row'] ?? $cell->row;
            $left = $bound['left'] ?? $leftLetter;
            $right = $bound['right'] ?? $rightLetter;
            $expectedFormula = "={$left}{$row}{$symbol}{$right}{$row}";
            $actualFormula = is_string($cell->formula ?? null) && $cell->formula !== '' ? $cell->formula : '(literal)';
            $formulas[] = $actualFormula;
            if ($actualFormula !== $expectedFormula) {
                $formulasPassed = false;
            }

            $rawValue = $cell->value ?? null;
            $numeric = WorkbookProblemMapper::normalizeNumericValue($rawValue);

            $sealed = $expectedInputs[$rowId] ?? null;
            $leftNum = is_array($sealed) && is_array($sealed['left'] ?? null)
                ? WorkbookProblemMapper::normalizeNumericValue($sealed['left']['number'] ?? null)
                : null;
            $rightNum = is_array($sealed) && is_array($sealed['right'] ?? null)
                ? WorkbookProblemMapper::normalizeNumericValue($sealed['right']['number'] ?? null)
                : null;

            $computedDiff = null;
            if ($leftNum !== null && $rightNum !== null) {
                $computedDiff = $op->expected($leftNum, $rightNum);
                $expectedValues[] = $computedDiff;
            }

            if ($op === BinaryFormula::Add && $computedDiff === null) {
                throw new OfficeException(ErrorCode::EvidenceUnavailable);
            }

            if ($numeric === null) {
                $valuesPassed = false;
                $values[] = is_scalar($rawValue) ? WorkbookProblemMapper::normalizeScalarCell($rawValue) : null;
            } else {
                $values[] = $numeric;

                if ($computedDiff !== null) {
                    if (abs((float) $numeric - (float) $computedDiff) > 1e-9) {
                        $valuesPassed = false;
                    }
                } else {
                    $expectedValues[] = $numeric;
                }
            }
        }

        $actualSum = FormulaSum::of($values);
        $expectedSum = FormulaSum::of($expectedValues);
        $sumPassed = $valuesPassed && $expectedValues !== [] && FormulaSum::matches($actualSum, $expectedSum);
        $passed = $rowIdsPassed && $formulasPassed && $valuesPassed && $sumPassed;

        return [
            'passed' => $passed,
            'row_ids' => $rowIds,
            'row_ids_passed' => $rowIdsPassed,
            'formulas' => $formulas,
            'formulas_passed' => $formulasPassed,
            'values' => $values,
            'expected_values' => $expectedValues,
            'values_passed' => $valuesPassed,
            'sum' => $actualSum,
            'expected_sum' => $expectedSum,
            'sum_passed' => $sumPassed,
        ];
    }

    /**
     * @param  array{
     *     op: BinaryFormula,
     *     bound_rows: list<array{row: int, left: string, right: string}>,
     *     receipt_marker: Marker,
     *     sheet_id: string,
     *     table_id: string,
     *     row_ids: list<string>,
     *     left_col_id: string,
     *     right_col_id: string,
     *     dest_col_id: string,
     *     left_letter: string,
     *     right_letter: string,
     *     expected_inputs: array<mixed>,
     *     written_cells: list<stdClass>,
     * }  $evidence
     * @return array{
     *     passed: bool,
     *     marker: Marker,
     *     row_ids: list<string>,
     *     row_ids_passed: bool,
     *     formulas: list<string>,
     *     expected_formulas: list<string>,
     *     formulas_passed: bool,
     *     values: list<string|int|float|bool|null>,
     *     expected_values: list<int|float>,
     *     values_passed: bool,
     *     sum: int|float,
     *     expected_sum: int|float,
     *     sum_passed: bool,
     * }
     */
    private function evaluateCurrent(string $resourceId, DriveWorkbookOperations $workbooks, array $evidence): array
    {
        $receiptMarker = $evidence['receipt_marker'];
        $targetRowIds = $evidence['row_ids'];
        $leftColId = $evidence['left_col_id'];
        $rightColId = $evidence['right_col_id'];
        $destColId = $evidence['dest_col_id'];
        $neededCols = array_values(array_unique([$leftColId, $rightColId, $destColId]));
        $op = $evidence['op'];
        $symbol = $op->symbol();

        $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($resourceId));
        $catalogMarker = WorkbookProblemMapper::marker($catalog['marker'] ?? null);
        $this->assertCurrentMarkerNotBehind($catalogMarker, $receiptMarker);

        $catalogTable = WorkbookSnapshot::findTable($catalog['workbook'] ?? null, $evidence['sheet_id'], $evidence['table_id']);
        if ($catalogTable === null) {
            throw OfficeException::temporarilyUnavailable('Committed table missing in current workbook.');
        }

        $catColMap = WorkbookSnapshot::columnMap($catalogTable);
        $catRowMap = WorkbookSnapshot::rowMap($catalogTable);
        $sliceCols = array_values(array_filter($neededCols, static fn (string $c): bool => isset($catColMap[$c])));
        $sliceRows = array_values(array_filter($targetRowIds, static fn (string $r): bool => isset($catRowMap[$r])));

        $live = WorkbookProblemMapper::call(
            static fn (): array => $workbooks->readTable($resourceId, $evidence['table_id'], $sliceCols, $sliceRows),
            unknownTargetCode: 'precondition_failed',
        );
        $currentMarker = WorkbookProblemMapper::marker($live['marker'] ?? null);
        $this->assertCurrentMarkerNotBehind($currentMarker, $receiptMarker);

        $table = $live['table'] ?? null;
        if (! $table instanceof stdClass || ($table->sheet_id ?? null) !== $evidence['sheet_id']) {
            throw OfficeException::temporarilyUnavailable('Committed table missing in current workbook.');
        }

        $colMap = WorkbookSnapshot::columnMap($table);
        $rowMap = WorkbookSnapshot::rowMap($table);
        if ($currentMarker->position !== $catalogMarker->position) {
            $liveCols = array_values(array_filter($neededCols, static fn (string $c): bool => isset($colMap[$c])));
            $liveRows = array_values(array_filter($targetRowIds, static fn (string $r): bool => isset($rowMap[$r])));
            if ($liveCols !== $sliceCols || $liveRows !== $sliceRows) {
                $live = WorkbookProblemMapper::call(
                    static fn (): array => $workbooks->readTable($resourceId, $evidence['table_id'], $liveCols, $liveRows),
                    unknownTargetCode: 'precondition_failed',
                );
                $reMarker = WorkbookProblemMapper::marker($live['marker'] ?? null);
                $this->assertCurrentMarkerNotBehind($reMarker, $receiptMarker);
                $currentMarker = $reMarker;
                $table = $live['table'] ?? null;
                if (! $table instanceof stdClass || ($table->sheet_id ?? null) !== $evidence['sheet_id']) {
                    throw OfficeException::temporarilyUnavailable('Committed table missing in current workbook.');
                }
                $colMap = WorkbookSnapshot::columnMap($table);
                $rowMap = WorkbookSnapshot::rowMap($table);
            }
        }

        $columnsExist = isset($colMap[$leftColId], $colMap[$rightColId], $colMap[$destColId]);
        $cellGrid = WorkbookSnapshot::indexCellGrid($live['ranges'] ?? null);

        $leftLetter = $columnsExist ? WorkbookProblemMapper::columnLetter($colMap[$leftColId]) : $evidence['left_letter'];
        $rightLetter = $columnsExist ? WorkbookProblemMapper::columnLetter($colMap[$rightColId]) : $evidence['right_letter'];

        $actualRowIds = [];
        $rowIdsPassed = $columnsExist && $targetRowIds !== [];
        $actualFormulas = [];
        $expectedFormulas = [];
        $formulasPassed = $columnsExist;
        $actualValues = [];
        $expectedValues = [];
        $valuesPassed = $columnsExist;
        $previousRow = 0;

        foreach ($targetRowIds as $rowId) {
            $rowNum = $rowMap[$rowId] ?? null;
            if (! $columnsExist || $rowNum === null || ($op === BinaryFormula::Subtract && $rowNum <= $previousRow)) {
                $rowIdsPassed = false;
                $formulasPassed = false;
                $valuesPassed = false;

                continue;
            }
            $previousRow = $rowNum;
            $actualRowIds[] = $rowId;

            $destCell = $cellGrid[$rowNum][$colMap[$destColId]] ?? null;
            $leftCell = $cellGrid[$rowNum][$colMap[$leftColId]] ?? null;
            $rightCell = $cellGrid[$rowNum][$colMap[$rightColId]] ?? null;

            $expectedFormula = "={$leftLetter}{$rowNum}{$symbol}{$rightLetter}{$rowNum}";
            $expectedFormulas[] = $expectedFormula;

            $destFormula = $destCell !== null && is_string($destCell->formula ?? null) && $destCell->formula !== ''
                ? $destCell->formula
                : null;
            $destRawVal = $destCell !== null ? ($destCell->value ?? null) : null;

            if ($destFormula !== null) {
                $actualFormulas[] = $destFormula;
                if ($destFormula !== $expectedFormula) {
                    $formulasPassed = false;
                }
            } else {
                $formulasPassed = false;
                $actualFormulas[] = is_scalar($destRawVal) && (string) $destRawVal !== '' ? (string) $destRawVal : '(empty)';
            }

            $destNum = WorkbookProblemMapper::normalizeNumericValue($destRawVal);
            $leftNum = WorkbookProblemMapper::normalizeNumericValue($leftCell !== null ? ($leftCell->value ?? null) : null);
            $rightNum = WorkbookProblemMapper::normalizeNumericValue($rightCell !== null ? ($rightCell->value ?? null) : null);

            if ($leftNum !== null && $rightNum !== null) {
                $computedDiff = $op->expected($leftNum, $rightNum);
                $expectedValues[] = $computedDiff;

                if ($destNum === null || abs((float) $destNum - (float) $computedDiff) > 1e-9) {
                    $valuesPassed = false;
                }
            } else {
                $valuesPassed = false;
            }

            if ($destNum !== null) {
                $actualValues[] = $destNum;
            } else {
                $valuesPassed = false;
                $actualValues[] = is_scalar($destRawVal) ? WorkbookProblemMapper::normalizeScalarCell($destRawVal) : null;
            }
        }

        if ($actualRowIds !== $targetRowIds) {
            $rowIdsPassed = false;
        }

        $actualSum = FormulaSum::of($actualValues);
        $expectedSum = FormulaSum::of($expectedValues);
        $sumPassed = $valuesPassed && $expectedValues !== [] && FormulaSum::matches($actualSum, $expectedSum);

        return [
            'passed' => $rowIdsPassed && $formulasPassed && $valuesPassed && $sumPassed,
            'marker' => $currentMarker,
            'row_ids' => $actualRowIds,
            'row_ids_passed' => $rowIdsPassed,
            'formulas' => $actualFormulas,
            'expected_formulas' => $expectedFormulas,
            'formulas_passed' => $formulasPassed,
            'values' => $actualValues,
            'expected_values' => $expectedValues,
            'values_passed' => $valuesPassed,
            'sum' => $actualSum,
            'expected_sum' => $expectedSum,
            'sum_passed' => $sumPassed,
        ];
    }

    /**
     * @param  list<string>  $rowIds
     * @param  list<string>  $formulas
     * @param  list<string|int|float|bool|null>  $values
     * @return list<stdClass>
     */
    private function formatChecks(
        array $rowIds,
        bool $rowIdsPassed,
        array $formulas,
        bool $formulasPassed,
        array $values,
        bool $valuesPassed,
        Marker $calculatedAt,
        int|float $sum,
        bool $sumPassed,
    ): array {
        return [
            (object) ['name' => 'row_ids', 'passed' => $rowIdsPassed, 'actual' => $rowIds],
            (object) ['name' => 'formulas', 'passed' => $formulasPassed, 'actual' => $formulas],
            (object) ['name' => 'calculated_values', 'passed' => $valuesPassed, 'actual' => $values],
            (object) ['name' => 'calculated_at', 'passed' => true, 'actual' => $calculatedAt->toStdClass()],
            (object) ['name' => 'sum', 'passed' => $sumPassed, 'actual' => $sum],
        ];
    }

    /** @param array<string, mixed> $conditions */
    private function requireConditionString(array $conditions, string $key): string
    {
        $val = $conditions[$key] ?? null;
        if (! is_string($val) || $val === '') {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }

        return $val;
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<string>
     */
    private function requireConditionStringList(array $conditions, string $key): array
    {
        $raw = $conditions[$key] ?? null;
        if (! is_array($raw) || $raw === []) {
            throw new OfficeException(ErrorCode::EvidenceUnavailable);
        }
        $list = [];
        foreach ($raw as $item) {
            if (! is_string($item) || $item === '') {
                throw new OfficeException(ErrorCode::EvidenceUnavailable);
            }
            $list[] = $item;
        }

        return $list;
    }

    private function assertCurrentMarkerNotBehind(Marker $current, Marker $receipt): void
    {
        if ($current->generation > $receipt->generation) {
            throw OfficeException::generationChanged('Workbook restored to a newer generation after receipt.');
        }
        if ($current->generation < $receipt->generation || $current->position < $receipt->position) {
            throw new OfficeException(ErrorCode::CalculationPending, 'Workbook state lags behind committed receipt.');
        }
    }
}

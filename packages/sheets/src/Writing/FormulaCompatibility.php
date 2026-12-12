<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Writing;

use stdClass;
use Vaulter\Ai\Core\Contracts\ProposalTargetCompatibility;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Sheets\Commands\FillFormula;
use Vaulter\Ai\Sheets\Commands\FillFormulaAddition;
use Vaulter\Ai\Sheets\Host\FormulaTargets;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Ai\Sheets\Host\WorkbookSnapshot;

/** Re-read a changed selection for human review. Sheets still validates every operand under the write lock. */
final readonly class FormulaCompatibility implements ProposalTargetCompatibility
{
    public function __construct(
        private SheetDocumentAccess $access,
        private ?ProposalTargetCompatibility $other = null,
    ) {}

    public function incompatibility(CallContext $initiator, StoredProposal $proposal): ?ErrorCode
    {
        $reason = $this->other?->incompatibility($initiator, $proposal);
        $plan = $proposal->plan;
        if ($reason !== null || ! $proposal->hasPayload || ! in_array($plan->command, [FillFormula::COMMAND, FillFormulaAddition::COMMAND], true)) {
            return $reason;
        }
        try {
            return WorkbookProblemMapper::call(fn (): ?ErrorCode => $this->compare(
                $initiator, $this->access->resource($initiator, $plan->resourceId, 'edit'), $plan,
            ), 'precondition_failed');
        } catch (OfficeException $failure) {
            return $failure->errorCode;
        }
    }

    private function compare(CallContext $context, ResourceEntry $resource, PreparedPlan $plan): ?ErrorCode
    {
        $pre = $plan->preconditions;
        $tableId = $pre['table_id'] ?? null;
        $scope = $pre['scope'] ?? null;
        $columns = [$pre['left_column_id'] ?? null, $pre['right_column_id'] ?? null, $pre['destination_column_id'] ?? null];
        if (! is_string($tableId) || ! in_array($scope, ['current_rows', 'fixed_members'], true)
            || ! array_all($columns, static fn (mixed $id): bool => is_string($id) && $id !== '')
            || $plan->targets === [] || ($pre['row_ids'] ?? null) !== $plan->targets
            || ($pre['protected_row_ids'] ?? []) !== [] || FormulaTargets::protectedRows($resource, $tableId, $plan->targets) !== []) {
            return ErrorCode::PreconditionFailed;
        }
        $meta = $this->access->metadata($context, $resource);
        if (($resource->writeMode ?? 'snapshot') !== 'snapshot' || ($pre['write_mode'] ?? 'snapshot') !== 'snapshot'
            || ($meta !== null && ($meta->writeMode !== 'snapshot' || $meta->generation !== $plan->base->generation))) {
            return ErrorCode::GenerationChanged;
        }
        if (($pre['schema'] ?? null) !== (int) $resource->schemaRevision) {
            return ErrorCode::SchemaChanged;
        }
        if ($meta !== null && $meta->stateVersion === ($pre['prepared_position'] ?? null)) {
            return null;
        }

        $read = $this->access->workbooks($context, $resource)->readTable(
            $plan->resourceId, $tableId, array_values(array_unique($columns)), $plan->targets,
        );
        $marker = WorkbookProblemMapper::marker($read['marker'] ?? null);
        if ($marker->generation !== $plan->base->generation) {
            return ErrorCode::GenerationChanged;
        }
        if ($marker->position < ($pre['prepared_position'] ?? $plan->base->position)) {
            return ErrorCode::ProjectionPending;
        }
        $table = $read['table'] ?? null;
        if (! $table instanceof stdClass || ($table->sheet_id ?? null) !== ($pre['sheet_id'] ?? null)) {
            return ErrorCode::PreconditionFailed;
        }
        if ($scope === 'current_rows' && WorkbookSnapshot::orderedRowIds($table) !== $plan->targets) {
            return ErrorCode::ScopeChanged;
        }
        $addresses = WorkbookSnapshot::columnMap($table);
        $bindings = WorkbookSnapshot::rowMap($table);
        $grid = WorkbookSnapshot::indexCellGrid($read['ranges'] ?? null);
        foreach ($plan->targets as $index => $id) {
            $row = $bindings[$id] ?? null;
            if ($row === null) {
                return ErrorCode::ScopeChanged;
            }
            foreach ($columns as $i => $column) {
                if (! isset($addresses[$column])) {
                    return ErrorCode::PreconditionFailed;
                }
                $cell = $grid[$row][$addresses[$column]] ?? null;
                if ($i === 2) {
                    if (! array_key_exists($index, $pre['expected_destination'] ?? [])) {
                        return ErrorCode::PreconditionFailed;
                    }
                    $expected = WorkbookProblemMapper::cellExpectationObject($pre['expected_destination'][$index]);
                    if (WorkbookSnapshot::cellContent($cell) !== ($expected === null ? null : get_object_vars($expected))) {
                        return ErrorCode::PreconditionFailed;
                    }
                } else {
                    $input = $pre['expected_inputs'][$id][$i === 0 ? 'left' : 'right'] ?? null;
                    $value = WorkbookProblemMapper::normalizeNumericValue($cell->value ?? null);
                    if ($value === null || $value !== WorkbookProblemMapper::normalizeNumericValue($input['number'] ?? null)
                        || ($cell->formula ?? null) !== ($input['formula'] ?? null)) {
                        return ErrorCode::PreconditionFailed;
                    }
                }
            }
        }

        return null;
    }
}

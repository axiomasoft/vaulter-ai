<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Host;

use Closure;
use Illuminate\Database\Connection;
use stdClass;
use Vaulter\Drive\Contracts\DriveExtension;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Contracts\GuardedWorkbookOperations;
use Vaulter\Sheets\Contracts\WorkbookFormulaAddition;
use Vaulter\Sheets\Contracts\WorkbookOperations;
use Vaulter\Sheets\Contracts\WorkbookRangeReader;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;

/**
 * DriveExtension binding Vaulter Sheets public WorkbookOperations port to the current DriveHandle actor.
 */
final readonly class DriveWorkbookOperations implements DriveExtension
{
    public function __construct(
        private DriveContext $context,
        private WorkbookOperations $workbooks,
    ) {}

    /** @return array<mixed> */
    public function catalog(string $node): array
    {
        return $this->workbooks->catalog($this->context, $node);
    }

    /**
     * @param  list<string>|null  $columns
     * @param  list<string>|null  $rowIds
     * @return array<mixed>
     */
    public function readTable(string $node, string $table, ?array $columns = null, ?array $rowIds = null): array
    {
        return $this->workbooks->readTable($this->context, $node, $table, $columns, $rowIds);
    }

    public function supportsRangeRead(): bool
    {
        return $this->workbooks instanceof WorkbookRangeReader;
    }

    /**
     * @param  list<string>  $fields
     * @return array{marker: WorkbookMarker, ranges: list<stdClass>}
     */
    public function readMarkedRange(string $node, string $sheet, string $range, int $maxCells, array $fields = []): array
    {
        if (! $this->workbooks instanceof WorkbookRangeReader) {
            throw new WorkbookProblem('unsupported_content', 422);
        }

        return $this->workbooks->readMarkedRange($this->context, $node, $sheet, $range, $maxCells, $fields);
    }

    /** @return array<mixed> */
    public function prepareFormula(
        string $node,
        string $table,
        string $destination,
        string $left,
        string $right,
        string $scope,
    ): array {
        return $this->workbooks->prepareFormula($this->context, $node, $table, $destination, $left, $right, $scope);
    }

    public function supportsAddition(): bool
    {
        return $this->workbooks instanceof WorkbookFormulaAddition;
    }

    /** @return array<mixed> */
    public function prepareAddition(string $node, string $table, string $destination, string $left, string $right): array
    {
        if (! $this->workbooks instanceof WorkbookFormulaAddition) {
            throw new WorkbookProblem('unsupported_content', 422);
        }

        return $this->workbooks->prepareAddition($this->context, $node, $table, $destination, $left, $right);
    }

    public function supportsGuarded(): bool
    {
        return $this->workbooks instanceof GuardedWorkbookOperations;
    }

    /**
     * @param  Closure(Connection, WorkbookMarker): bool  $guard
     * @return array<mixed>
     */
    public function commitGuarded(string $node, WorkbookCommand $command, Connection $connection, Closure $guard): array
    {
        if (! $this->workbooks instanceof GuardedWorkbookOperations) {
            throw new WorkbookProblem('unsupported_content', 422);
        }

        return $this->workbooks->commitGuarded($this->context, $node, $command, $connection, $guard);
    }

    /** @return array<mixed> */
    public function guardedStatus(string $node, string $command, ?string $fingerprint = null): array
    {
        if (! $this->workbooks instanceof GuardedWorkbookOperations) {
            throw new WorkbookProblem('unsupported_content', 422);
        }

        return $this->workbooks->guardedStatus($this->context, $node, $command, $fingerprint);
    }

    /** @return array<mixed> */
    public function commit(string $node, WorkbookCommand $command): array
    {
        return $this->workbooks->commit($this->context, $node, $command);
    }

    /** @return array<mixed> */
    public function status(string $node, string $command): array
    {
        return $this->workbooks->status($this->context, $node, $command);
    }

    /** @return array<mixed> */
    public function verify(string $node, string $command): array
    {
        return $this->workbooks->verify($this->context, $node, $command);
    }
}

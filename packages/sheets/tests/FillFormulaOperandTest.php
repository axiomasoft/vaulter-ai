<?php

declare(strict_types=1);

use stdClass;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Contracts\WorkbookOperations;
use Vaulter\Sheets\Data\WorkbookCommand;

uses(OfficeTestCase::class);

test('fill formula seals operand formulas from the marker-aligned read, not the earlier catalog', function (): void {
    $fixture = new SheetCommandFixture($this->app, automatic: true);
    $realOps = $this->app->make(WorkbookOperations::class);
    $this->app->instance(WorkbookOperations::class, new class($realOps) implements WorkbookOperations
    {
        public function __construct(private readonly WorkbookOperations $inner) {}

        public function catalog(DriveContext $context, string $node): array
        {
            $raw = $this->inner->catalog($context, $node);
            $copy = json_decode(json_encode($raw, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $cellData = $copy->workbook->native->sheets->expenses->cellData ?? null;
            if ($cellData instanceof stdClass) {
                foreach (get_object_vars($cellData) as $row) {
                    if (! $row instanceof stdClass) {
                        continue;
                    }
                    foreach (get_object_vars($row) as $cell) {
                        if ($cell instanceof stdClass) {
                            $cell->f = '=STALE';
                        }
                    }
                }
            }
            $result = [];
            foreach (get_object_vars($copy) as $key => $value) {
                $result[$key] = $value;
            }

            return $result;
        }

        public function readTable(DriveContext $context, string $node, string $table, ?array $columns = null, ?array $rowIds = null): array
        {
            return $this->inner->readTable($context, $node, $table, $columns, $rowIds);
        }

        public function prepareFormula(DriveContext $context, string $node, string $table, string $destination, string $left, string $right, string $scope): array
        {
            return $this->inner->prepareFormula($context, $node, $table, $destination, $left, $right, $scope);
        }

        public function commit(DriveContext $context, string $node, WorkbookCommand $command): array
        {
            return $this->inner->commit($context, $node, $command);
        }

        public function status(DriveContext $context, string $node, string $command): array
        {
            return $this->inner->status($context, $node, $command);
        }

        public function verify(DriveContext $context, string $node, string $command): array
        {
            return $this->inner->verify($context, $node, $command);
        }
    });

    $read = $fixture->call(OfficeOperation::Read, [
        'selector' => (object) [
            'kind' => 'sheet_table',
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'columns' => ['plan', 'actual'],
            'row_ids' => ['r-telecom'],
        ],
    ]);
    $prepared = $fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@1',
        'read_token' => $read->result->read_token,
        'arguments' => (object) [
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'scope' => 'fixed_members',
            'destination_column_id' => 'delta',
            'expression' => (object) ['op' => 'subtract', 'left_column_id' => 'actual', 'right_column_id' => 'plan'],
        ],
    ]);
    expect($prepared->ok)->toBeTrue();

    $stored = $this->app->make(Proposals::class)->find(
        $fixture->context,
        $fixture->node->id,
        $prepared->result->proposal_id,
    );
    $inputs = $stored?->plan->preconditions['expected_inputs']['r-telecom'] ?? null;

    expect($inputs['left']['formula'] ?? null)->toBeNull()
        ->and($inputs['right']['formula'] ?? null)->toBeNull();
});

<?php

declare(strict_types=1);

use stdClass;
use Vaulter\Ai\Core\Contracts\ProposalTargetCompatibility;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Workspace\ProposalDiffBuilder;
use Vaulter\Ai\Sheets\Host\FormulaTargets;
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

test('the review uses stable IDs after a shift and requests a new comparison when membership or values change', function (): void {
    $fixture = new SheetCommandFixture($this->app, automatic: false);
    $compatibility = $this->app->make(ProposalTargetCompatibility::class);
    $prepare = function (string $scope) use ($fixture) {
        $read = $fixture->call(OfficeOperation::Read, [
            'selector' => (object) [
                'kind' => 'sheet_table', 'sheet_id' => 'expenses', 'table_id' => 'costs',
                'columns' => ['plan', 'actual', 'delta'],
                ...($scope === 'fixed_members' ? ['row_ids' => ['r-telecom', 'r-fees']] : []),
            ],
        ]);
        $result = $fixture->call(OfficeOperation::Prepare, [
            'command' => 'sheet.fill_formula@1', 'read_token' => $read->result->read_token,
            'arguments' => (object) [
                'sheet_id' => 'expenses', 'table_id' => 'costs', 'scope' => $scope,
                'destination_column_id' => 'delta',
                'expression' => (object) ['op' => 'subtract', 'left_column_id' => 'actual', 'right_column_id' => 'plan'],
            ],
        ]);
        expect($result->ok)->toBeTrue();

        return app(Proposals::class)->find($fixture->context, $fixture->node->id, $result->result->proposal_id);
    };
    $fixed = $prepare('fixed_members');
    $all = $prepare('current_rows');
    $diff = app(ProposalDiffBuilder::class)->build($fixed);
    expect($diff['inputs'][1]['change'])->toMatchArray([
        'address' => 'D4', 'before' => 77, 'expression' => '=C4-B4', 'result' => 10, 'protected' => false,
    ]);
    $fixture->humanInsertRowBefore('expenses', 'costs', 'r-telecom', ['plan' => 1, 'actual' => 9]);
    expect($compatibility->incompatibility($fixture->context, $fixed))->toBeNull()
        ->and($compatibility->incompatibility($fixture->context, $all))->toBe(ErrorCode::ScopeChanged);
    $fixture->humanSetNumber('expenses', 3, 3, (object) ['number' => 120], 121);
    expect($compatibility->incompatibility($fixture->context, $fixed))->toBe(ErrorCode::PreconditionFailed)
        ->and($fixed->plan->targets)->toBe(['r-telecom', 'r-fees']);
});

test('host restrictions only disclose selected rows and malformed restrictions never open the batch', function (): void {
    $entry = static fn (mixed $policy) => new ResourceEntry(
        'sheet', ResourceType::Sheet, 'Costs', metadata: ['protected_formula_rows' => $policy],
    );
    $rows = ['first', 'second'];
    expect(FormulaTargets::protectedRows(
        $entry(['costs' => ['unrelated', 'second']]), 'costs', $rows,
    ))->toBe(['second']);
    foreach ([['costs' => null], ['r-telecom'], ['other' => [null]], ['' => ['first']]] as $policy) {
        expect(fn () => FormulaTargets::protectedRows($entry($policy), 'costs', $rows))
            ->toThrow(OfficeException::class);
    }
});

test('protecting one selected row between proposal and commit stops the entire owner write', function (): void {
    $directory = new class($this->app->make(ResourceDirectory::class)) implements ResourceDirectory
    {
        public array $policy = [];

        public function __construct(private ResourceDirectory $inner) {}

        public function findAccessible(CallContext $context, string $resourceId, string $permission = 'view'): ?ResourceEntry
        {
            $entry = $this->inner->findAccessible($context, $resourceId, $permission);

            return $entry === null ? null : new ResourceEntry(...array_replace(get_object_vars($entry), [
                'metadata' => ['protected_formula_rows' => $this->policy] + $entry->metadata,
            ]));
        }

        public function filterAccessible(CallContext $context, array $resourceIds, string $permission = 'view'): array
        {
            return $this->inner->filterAccessible($context, $resourceIds, $permission);
        }

        public function searchCandidates(CallContext $context, string $query, ?ResourceType $resourceType, int $maxCandidates): array
        {
            return $this->inner->searchCandidates($context, $query, $resourceType, $maxCandidates);
        }
    };
    $this->app->instance(ResourceDirectory::class, $directory);
    $fixture = new SheetCommandFixture($this->app, automatic: true);
    $read = $fixture->call(OfficeOperation::Read, [
        'selector' => (object) [
            'kind' => 'sheet_table', 'sheet_id' => 'expenses', 'table_id' => 'costs',
            'columns' => ['plan', 'actual', 'delta'], 'row_ids' => ['r-telecom', 'r-fees'],
        ],
    ]);
    $prepared = $fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@1', 'read_token' => $read->result->read_token,
        'arguments' => (object) [
            'sheet_id' => 'expenses', 'table_id' => 'costs', 'scope' => 'fixed_members',
            'destination_column_id' => 'delta',
            'expression' => (object) ['op' => 'subtract', 'left_column_id' => 'actual', 'right_column_id' => 'plan'],
        ],
    ]);
    expect($prepared->ok)->toBeTrue();
    $before = $fixture->snapshot();
    $directory->policy = ['costs' => ['r-fees']];
    $outcome = $fixture->call(OfficeOperation::Commit, [
        'command_id' => 'restricted-batch', 'proposal_id' => $prepared->result->proposal_id,
        'digest' => $prepared->result->digest,
    ]);
    expect($outcome->ok && ($outcome->result->state ?? null) === 'committed')->toBeFalse()
        ->and($fixture->snapshot()->stateVersion)->toBe($before->stateVersion)
        ->and($fixture->snapshot()->contentHash)->toBe($before->contentHash);
});

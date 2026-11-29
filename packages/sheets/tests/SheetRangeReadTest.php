<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\NextAction;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Operations\DispatchOfficeOperation;
use Vaulter\Ai\Core\Operations\Read;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\ReadTokens;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Sheets\Host\DriveWorkbookOperations;
use Vaulter\Ai\Sheets\Host\SheetResourceDirectory;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Documents\Events\Documents\DocumentContentUpdated;
use Vaulter\Documents\Events\Revisions\DocumentRestored;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Enums\Access\InheritanceRestriction;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Sheets\Contracts\WorkbookOperations;
use Vaulter\Sheets\Contracts\WorkbookRangeReader;
use Vaulter\Sheets\Contracts\WorkbookRuntime;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Projections\PublishCellProjection;
use Vaulter\Sheets\Runtime\HttpWorkbookRuntime;
use Vaulter\Sheets\Runtime\RuntimeWire;

uses(OfficeTestCase::class);

function budgetV2Workbook(): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(__DIR__.'/Fixtures/budget-v2.json'), true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

function officeSheetCases(): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(__DIR__.'/Fixtures/office-cases.json'), true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

function callRangePhpAndHttp(
    OfficeTestCase $test,
    SheetCommandFixture $fixture,
    array $input,
    ?int $expectedHttpStatus = null,
    ?WireValidator $validator = null,
): array {
    /** @var array<string, mixed> $phpInput */
    $phpInput = get_object_vars(json_decode(json_encode($input, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR));
    $php = $fixture->call(OfficeOperation::Read, $phpInput);

    $http = $test->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1,
        'operation' => 'office.read',
        'input' => ['resource_id' => $fixture->node->id] + $input,
    ], ['Authorization' => 'Bearer scenario-test-token']);

    if ($expectedHttpStatus !== null) {
        $http->assertStatus($expectedHttpStatus);
    }

    $phpArr = $php->toArray();
    $httpArr = $http->json();
    if (($phpArr['ok'] ?? false) === true && ($httpArr['ok'] ?? false) === true) {
        expect($phpArr['result']['read_token'] ?? null)->toBeString()->toStartWith('rt-')
            ->and($httpArr['result']['read_token'] ?? null)->toBeString()->toStartWith('rt-');
        $phpArr['result']['read_token'] = '<read_token>';
        $httpArr['result']['read_token'] = '<read_token>';
    }

    $httpDecoded = json_decode((string) $http->getContent(), false, 512, JSON_THROW_ON_ERROR);
    expect($phpArr)->toBe($httpArr);

    if ($validator !== null) {
        expect($validator->isValidMessage($php->toStdClass()))->toBeTrue()
            ->and($validator->isValidMessage($httpDecoded))->toBeTrue();
    }

    return [$php, $http];
}

test('sheet_range refuses accessible workbooks when disabled or backed by a legacy six-method owner while hiding forbidden resources', function (): void {
    $fixture = new SheetCommandFixture($this->app, automatic: true, workbook: budgetV2Workbook());
    $fixture->authorizeHttp();

    // Default config ships with range_read.enabled = false.
    expect(config('vaulter-ai-sheets.range_read.enabled'))->toBeFalse();

    $rangeInput = [
        'selector' => [
            'kind' => 'sheet_range',
            'sheet_id' => 'grid',
            'range' => 'A1:B1',
        ],
    ];

    [$disabledPhp] = callRangePhpAndHttp($this, $fixture, $rangeInput, 422);
    expect($disabledPhp->ok)->toBeFalse()
        ->and($disabledPhp->errorCode)->toBe(ErrorCode::UnsupportedContent)
        ->and($disabledPhp->nextAction)->toBe(NextAction::Stop);

    // Forbidden resource still returns 404 resource_unavailable even when range_read is disabled.
    $secretFolder = $fixture->drive->folders()->create('SecretRange');
    $fixture->drive->access()->restrictInheritance($secretFolder->id, InheritanceRestriction::Empty);
    $secretNode = Documents::in($fixture->drive)->create('Секрет диапазон', 'vaulter/spreadsheet', budgetV2Workbook(), $secretFolder->id);

    $secretResp = $this->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1,
        'operation' => 'office.read',
        'input' => ['resource_id' => $secretNode->id] + $rangeInput,
    ], ['Authorization' => 'Bearer scenario-test-token']);
    $secretResp->assertStatus(404);
    expect($secretResp->json('error.code'))->toBe('resource_unavailable');

    // Enabling config with a legacy 6-method WorkbookOperations returns 422 unsupported_content for sheet_range
    // while keeping sheet_catalog, sheet_table, and sheet.fill_formula@1 functional.
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);

    $realOwner = $this->app->make(WorkbookOperations::class);
    $legacyOwner = new class($realOwner) implements WorkbookOperations
    {
        public function __construct(private readonly WorkbookOperations $inner) {}

        public function catalog(DriveContext $context, string $node): array
        {
            return $this->inner->catalog($context, $node);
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
    };
    $this->app->instance(WorkbookOperations::class, $legacyOwner);

    expect($fixture->drive->actingAs($fixture->actor)->extension(DriveWorkbookOperations::class)->supportsRangeRead())->toBeFalse();

    [$legacyPhp] = callRangePhpAndHttp($this, $fixture, $rangeInput, 422);
    expect($legacyPhp->errorCode)->toBe(ErrorCode::UnsupportedContent);

    $catalog = $fixture->call(OfficeOperation::Read, ['selector' => (object) ['kind' => 'sheet_catalog']]);
    $tableRead = $fixture->call(OfficeOperation::Read, [
        'selector' => (object) [
            'kind' => 'sheet_table',
            'sheet_id' => 'budget',
            'table_id' => 'monthly',
            'columns' => ['income', 'rent'],
            'row_ids' => ['jan', 'feb'],
        ],
    ]);
    expect($catalog->ok)->toBeTrue()->and($tableRead->ok)->toBeTrue();

    $prep = $fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@1',
        'read_token' => $tableRead->result->read_token,
        'arguments' => (object) [
            'sheet_id' => 'budget',
            'table_id' => 'monthly',
            'scope' => 'fixed_members',
            'destination_column_id' => 'balance',
            'expression' => (object) ['op' => 'subtract', 'left_column_id' => 'income', 'right_column_id' => 'rent'],
        ],
    ]);
    expect($prep->ok)->toBeTrue();
});

test('budget-v2 sheet_range matches office-cases fields, grid formatting, spill cells, owner HTTP parity, and rejects range tokens for writes', function (): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);

    $fixture = new SheetCommandFixture($this->app, automatic: true, workbook: budgetV2Workbook());
    $fixture->authorizeHttp();
    $rangeValidator = new WireValidator(sheetRange: true);
    $cases = officeSheetCases();

    $runtimeCommand = config('vaulter-sheets.runtime_command');
    $runtime = $this->app->make(WorkbookRuntime::class);
    $exchanges = [];
    $counted = Mockery::mock(WorkbookRuntime::class);
    $counted->shouldReceive('exchange')->andReturnUsing(static function (stdClass $request) use ($runtime, &$exchanges): stdClass {
        $exchanges[] = $request->operation;

        return $runtime->exchange($request);
    });
    $this->app->instance(WorkbookRuntime::class, $counted);
    $this->app->forgetInstance(WorkbookOperations::class);
    $this->app->forgetInstance(WorkbookRangeReader::class);

    // 1. Read grid!A1:E3 on fresh budget-v2 (unindexed runtime path) and compare with Sheets HTTP /ranges.
    $allFields = ['value', 'formula', 'literal', 'display_text', 'number_format', 'calc_error', 'calculated_position'];
    [$gridPhp] = callRangePhpAndHttp($this, $fixture, [
        'selector' => [
            'kind' => 'sheet_range',
            'sheet_id' => 'grid',
            'range' => 'A1:E3',
            'fields' => $allFields,
        ],
        'limit' => 3,
    ], 200, $rangeValidator);

    $gridCells = [];
    foreach ($gridPhp->result->data->cells as $cell) {
        $gridCells[$cell->a1] = $cell;
    }

    expect($gridCells)->toHaveCount(15)
        ->and($gridCells['A1']->value)->toBe(45659)
        ->and($gridCells['A1']->literal)->toBe(45659)
        ->and($gridCells['A1']->formula)->toBeNull()
        ->and($gridCells['A1']->display_text)->toBe('2025-01-02')
        ->and($gridCells['A1']->number_format)->toBe('yyyy-mm-dd')
        ->and($gridCells['A1']->calc_error)->toBeNull()
        ->and($gridCells['B1']->value)->toBe(45659)
        ->and($gridCells['B1']->display_text)->toBe('')
        ->and($gridCells['B1']->number_format)->toBe(';;;')
        ->and($gridCells['C1']->formula)->toBe('=1/0')
        ->and($gridCells['C1']->literal)->toBeNull()
        ->and($gridCells['C1']->value)->toBe('#DIV/0!')
        ->and($gridCells['C1']->calc_error)->toBe('#DIV/0!')
        ->and($gridCells['D3']->formula)->toBeNull()
        ->and($gridCells['D3']->literal)->toBeNull()
        ->and($gridCells['D3']->value)->toBe(3)
        ->and($gridCells['D3']->display_text)->toBe('3')
        ->and($gridCells['D3']->calc_error)->toBeNull()
        ->and($gridCells['E1']->formula)->toBe('="#DIV/0!"')
        ->and($gridCells['E1']->value)->toBe('#DIV/0!')
        ->and($gridCells['E1']->calc_error)->toBeNull();

    foreach ($gridPhp->result->data->cells as $cell) {
        expect($cell->calculated_position)->toBe($gridPhp->result->marker->position);
    }

    $this->actingAs($fixture->actor);
    $sheetsGridHttp = $this->getJson(
        '/api/vaulter-sheets/v1/workbooks/'.$fixture->node->id.'/ranges?sheet_id=grid&range=A1%3AE3&fields='.implode(',', $allFields)
    )->assertOk();
    foreach ($gridPhp->toArray()['result']['data']['cells'] as $idx => $cell) {
        $httpCell = $sheetsGridHttp->json("data.0.cells.{$idx}");
        expect($httpCell)->toBeArray();
        ksort($cell);
        ksort($httpCell);
        expect($cell)->toBe($httpCell);
    }

    // 2. Commit E2=C2+D2 and E3=C3+D3 via owner, then commit sheet.fill_formula@1 to get a valid receipt for after_receipt.
    $ops = $fixture->drive->actingAs($fixture->actor)->extension(DriveWorkbookOperations::class);
    $cat = $ops->catalog($fixture->node->id);
    $addCommit = $ops->commit($fixture->node->id, new WorkbookCommand(
        id: 'seed-budget-add-formulas',
        policy: 'exact_base',
        generation: $cat['marker']->generation,
        ifMatch: $cat['etag'],
        commands: [
            (object) ['kind' => 'set_formula', 'sheet_id' => 'budget', 'row' => 2, 'column' => 5, 'expected' => null, 'formula' => '=C2+D2'],
            (object) ['kind' => 'set_formula', 'sheet_id' => 'budget', 'row' => 3, 'column' => 5, 'expected' => null, 'formula' => '=C3+D3'],
        ],
    ));
    expect($addCommit['state'])->toBe('committed');

    $tableReadInput = get_object_vars(json_decode(json_encode($cases['table_read_before_subtract']['input'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR));
    $tableBeforeSubtract = $fixture->call(OfficeOperation::Read, $tableReadInput);
    expect($tableBeforeSubtract->ok)->toBeTrue();
    $prepSub = $fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@1',
        'read_token' => $tableBeforeSubtract->result->read_token,
        'arguments' => json_decode(json_encode($cases['prepare_subtract']['input']['arguments'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR),
    ]);
    expect($prepSub->ok)->toBeTrue();
    $commitSub = $fixture->call(OfficeOperation::Commit, [
        'command_id' => 'budget-subtract-1',
        'proposal_id' => $prepSub->result->proposal_id,
        'digest' => $prepSub->result->digest,
    ]);
    expect($commitSub->ok)->toBeTrue();
    $receiptId = $commitSub->result->receipt_id;

    // 3. Execute read_range_after_add selector from office-cases.json with after_receipt over PHP and HTTP.
    $rangeInput = $cases['read_range_after_add']['input'];
    $rangeInput['after_receipt'] = $receiptId;
    unset($rangeInput['resource_id']);

    $exchanges = [];
    Config::set('vaulter-sheets.runtime_command', ['no-sheets-runtime-test-fixture']);

    $a1 = ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'fields' => $allFields]];
    [$indexedA1] = callRangePhpAndHttp($this, $fixture, $a1, 200, $rangeValidator);
    $catalog = $fixture->catalog();
    $indexedOwner = $fixture->drive->actingAs($fixture->actor)->extension(DriveWorkbookOperations::class);
    $ownerA1 = $indexedOwner->readMarkedRange($fixture->node->id, 'grid', 'A1', 1, $allFields);
    $ownerHttp = $this->getJson('/api/vaulter-sheets/v1/workbooks/'.$fixture->node->id.'/ranges?sheet_id=grid&range=A1&fields='.implode(',', $allFields))
        ->assertOk()->json('data.0.cells');
    expect($ownerA1['marker'])->toEqual($catalog['marker'])
        ->and($ownerA1['ranges'][0]->cells)->toEqual($ownerHttp)
        ->and($indexedA1->toArray()['result']['data']['cells'])->toEqual($ownerHttp);
    [$indexedGrid] = callRangePhpAndHttp($this, $fixture, [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1:E3', 'fields' => $allFields],
    ], 200, $rangeValidator);
    $liveGrid = $gridPhp->toArray()['result']['data']['cells'];
    foreach ($liveGrid as &$cell) {
        $cell['calculated_position'] = $catalog['marker']->position;
    }
    unset($cell);
    expect($indexedGrid->toArray()['result']['data']['cells'])->toBe($liveGrid);

    [$budgetPhp] = callRangePhpAndHttp($this, $fixture, $rangeInput, 200, $rangeValidator);
    $expectedExample = $cases['read_result_example']['result'];
    expect($budgetPhp->result->truncated)->toBeFalse()
        ->and($budgetPhp->result->next_cursor)->toBeNull()
        ->and($budgetPhp->result->data->kind)->toBe('sheet_range')
        ->and($budgetPhp->result->data->sheet_id)->toBe('budget')
        ->and($budgetPhp->result->data->range)->toBe('E2:E3')
        ->and($budgetPhp->result->marker->generation)->toBe($commitSub->result->marker->generation)
        ->and($budgetPhp->result->marker->position)->toBe($commitSub->result->marker->position);

    foreach ($expectedExample['data']['cells'] as $idx => $expectedCell) {
        $actual = $budgetPhp->toArray()['result']['data']['cells'][$idx];
        $expectedCell['calculated_position'] = $budgetPhp->result->marker->position;
        expect($actual)->toBe($expectedCell);
    }

    $sheetsBudgetHttp = $this->getJson(
        '/api/vaulter-sheets/v1/workbooks/'.$fixture->node->id.'/ranges?sheet_id=budget&range=E2%3AE3&fields='.implode(',', $allFields)
    )->assertOk();
    foreach ($budgetPhp->toArray()['result']['data']['cells'] as $idx => $cell) {
        $httpCell = $sheetsBudgetHttp->json("data.0.cells.{$idx}");
        expect($httpCell)->toBeArray();
        ksort($cell);
        ksort($httpCell);
        expect($cell)->toBe($httpCell);
    }
    expect($exchanges)->toBe([]);
    $candidate = new WorkbookCommand('needs-live-calculator', 'exact_base', $catalog['marker']->generation, $catalog['etag'], [
        (object) ['kind' => 'set_number', 'sheet_id' => 'budget', 'row' => 4, 'column' => 5, 'expected' => (object) ['number' => 77], 'value' => 79],
    ]);
    expect(fn () => $indexedOwner->commit($fixture->node->id, $candidate))->toThrow(WorkbookProblem::class, 'runtime_failed');
    expect($exchanges)->toBe(['apply'])->and($fixture->catalog()['marker'])->toEqual($catalog['marker']);
    Config::set('vaulter-sheets.runtime_command', $runtimeCommand);

    // 4. Omitting fields defaults strictly to ["value", "formula"].
    [$defaultFieldsPhp] = callRangePhpAndHttp($this, $fixture, [
        'selector' => [
            'kind' => 'sheet_range',
            'sheet_id' => 'budget',
            'range' => 'E2:E3',
        ],
    ], 200, $rangeValidator);
    expect($defaultFieldsPhp->toArray()['result']['data']['cells'])->toBe([
        ['sheet_id' => 'budget', 'a1' => 'E2', 'row' => 2, 'column' => 5, 'value' => 450, 'formula' => '=C2+D2'],
        ['sheet_id' => 'budget', 'a1' => 'E3', 'row' => 3, 'column' => 5, 'value' => 390, 'formula' => '=C3+D3'],
    ]);

    // 5. Verify persisted ReadTokenRecord and forbid sheet_range read_token for write commands.
    $verifiedToken = $this->app->make(ReadTokens::class)->verify($fixture->context, $budgetPhp->result->read_token, $fixture->node->id);
    expect($verifiedToken->selectorKind)->toBe('sheet_range')
        ->and($verifiedToken->completeScope)->toBeTrue()
        ->and($verifiedToken->dependencies['sheet_id'])->toBe('budget')
        ->and($verifiedToken->dependencies['range'])->toBe('E2:E3')
        ->and($verifiedToken->dependencies['fields'])->toBe($allFields);

    $writeWithRangeToken = $fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@1',
        'read_token' => $budgetPhp->result->read_token,
        'arguments' => json_decode(json_encode($cases['prepare_subtract']['input']['arguments'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR),
    ]);
    expect($writeWithRangeToken->ok)->toBeFalse()
        ->and($writeWithRangeToken->errorCode)->toBe(ErrorCode::PreconditionFailed)
        ->and($writeWithRangeToken->nextAction)->toBe(NextAction::Reread);
});

test('sheet_range enforces row, cell, syntax, out-of-bounds, and byte boundaries identically across PHP and HTTP before SQL or Node', function (): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);

    $fixture = new SheetCommandFixture($this->app, automatic: true, workbook: budgetV2Workbook());
    $fixture->authorizeHttp();
    $rangeValidator = new WireValidator(sheetRange: true);

    $matrix = [
        'single A1 limit 1' => ['grid', 'A1', 1, null, 200, null, 1],
        '20 rows A1:A20 limit 20' => ['grid', 'A1:A20', 20, null, 200, null, 20],
        '21 rows A1:A21 limit 20' => ['grid', 'A1:A21', 20, null, 413, ErrorCode::LimitExceeded, 0],
        '100 cols A1:CV1 limit 1' => ['grid', 'A1:CV1', 1, ['value'], 200, null, 100],
        '101 cols A1:CW1 limit 1' => ['grid', 'A1:CW1', 1, ['value'], 413, ErrorCode::LimitExceeded, 0],
        'limit 0' => ['grid', 'A1', 0, null, 400, ErrorCode::InvalidInput, 0],
        'limit 21' => ['grid', 'A1', 21, null, 413, ErrorCode::LimitExceeded, 0],
        'reversed B3:A1' => ['grid', 'B3:A1', 20, null, 400, ErrorCode::InvalidInput, 0],
        'leading zero A01' => ['grid', 'A01', 20, null, 400, ErrorCode::InvalidInput, 0],
        'beyond sheet A201' => ['grid', 'A201', 1, null, 404, ErrorCode::ResourceUnavailable, 0],
        'unknown sheet' => ['missing', 'A1', 1, null, 404, ErrorCode::ResourceUnavailable, 0],
    ];

    foreach ($matrix as $label => [$sheetId, $range, $limit, $fields, $status, $errorCode, $expectedCount]) {
        $selector = ['kind' => 'sheet_range', 'sheet_id' => $sheetId, 'range' => $range];
        if ($fields !== null) {
            $selector['fields'] = $fields;
        }
        $input = ['selector' => $selector, 'limit' => $limit];

        if ($errorCode === ErrorCode::LimitExceeded) {
            // Assert zero SQL/Node calls when rectangular bounds fail pre-checks.
            $realRuntime = $this->app->make(WorkbookRuntime::class);
            $mockRuntime = Mockery::mock(WorkbookRuntime::class);
            $mockRuntime->shouldNotReceive('exchange');
            $this->app->instance(WorkbookRuntime::class, $mockRuntime);
            [$php] = callRangePhpAndHttp($this, $fixture, $input, $status, $rangeValidator);
            $this->app->instance(WorkbookRuntime::class, $realRuntime);
            expect($php->ok)->toBeFalse($label)
                ->and($php->errorCode)->toBe(ErrorCode::LimitExceeded, $label)
                ->and($php->nextAction)->toBe(NextAction::Narrow, $label);

            continue;
        }

        [$php] = callRangePhpAndHttp($this, $fixture, $input, $status, $rangeValidator);
        if ($errorCode === null) {
            expect($php->ok)->toBeTrue($label)
                ->and($php->result->data->cells)->toHaveCount($expectedCount, $label);
        } else {
            expect($php->ok)->toBeFalse($label)
                ->and($php->errorCode)->toBe($errorCode, $label);
        }
    }

    // Additional malformed selector inputs (cursor, bad fields, lowercase range, multibyte > 255 bytes sheet_id).
    foreach ([
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'e2:e3']],
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'fields' => []]],
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'fields' => ['value', 'value']]],
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'fields' => ['unknown']]],
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'fields' => [['nested' => true]]]],
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'table_id' => 'monthly']],
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1'], 'cursor' => 'cursor-1'],
        ['selector' => ['kind' => 'sheet_range', 'sheet_id' => str_repeat('я', 130), 'range' => 'A1']],
    ] as $badInput) {
        [$badPhp] = callRangePhpAndHttp($this, $fixture, $badInput, 400);
        expect($badPhp->errorCode)->toBe(ErrorCode::InvalidInput);
    }

    // Wire byte budget: exact 16384 passes with read_token; 16385 fails with 413 limit_exceeded and issues no token.
    $ops = $fixture->drive->actingAs($fixture->actor)->extension(DriveWorkbookOperations::class);
    $cat = $ops->catalog($fixture->node->id);
    $seedText = $ops->commit($fixture->node->id, new WorkbookCommand(
        id: 'seed-byte-boundary-probe',
        policy: 'exact_base',
        generation: $cat['marker']->generation,
        ifMatch: $cat['etag'],
        commands: [
            (object) ['kind' => 'set_text', 'sheet_id' => 'grid', 'row' => 10, 'column' => 1, 'expected' => null, 'value' => ''],
        ],
    ));
    expect($seedText['state'])->toBe('committed');

    $probeInput = [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A10', 'fields' => ['value']],
    ];
    $emptyResp = $fixture->call(OfficeOperation::Read, [
        'selector' => (object) ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A10', 'fields' => ['value']],
    ]);
    expect($emptyResp->ok)->toBeTrue();
    $overhead = $emptyResp->wireBytes();
    $maxBytes = (int) config('vaulter-ai.limits.read_max_bytes', 16384);
    $exactLen = $maxBytes - $overhead;
    expect($exactLen)->toBeGreaterThan(1000);

    $cat = $ops->catalog($fixture->node->id);
    $setExact = $ops->commit($fixture->node->id, new WorkbookCommand(
        id: 'set-exact-16384',
        policy: 'exact_base',
        generation: $cat['marker']->generation,
        ifMatch: $cat['etag'],
        commands: [
            (object) ['kind' => 'set_text', 'sheet_id' => 'grid', 'row' => 10, 'column' => 1, 'expected' => (object) ['text' => ''], 'value' => str_repeat('a', $exactLen)],
        ],
    ));
    expect($setExact['state'])->toBe('committed');

    $db = $this->app->make(OfficeDatabase::class);
    $tokensBeforeExact = $db->query('ai_read_tokens')->count();
    [$exactPhp, $exactHttp] = callRangePhpAndHttp($this, $fixture, $probeInput, 200, $rangeValidator);
    expect($exactPhp->ok)->toBeTrue()
        ->and($exactPhp->wireBytes())->toBe($maxBytes)
        ->and(strlen((string) $exactHttp->getContent()))->toBe($maxBytes)
        ->and($exactPhp->result->read_token)->toStartWith('rt-')
        ->and($db->query('ai_read_tokens')->count())->toBe($tokensBeforeExact + 2);

    $cat = $ops->catalog($fixture->node->id);
    $setOver = $ops->commit($fixture->node->id, new WorkbookCommand(
        id: 'set-over-16385',
        policy: 'exact_base',
        generation: $cat['marker']->generation,
        ifMatch: $cat['etag'],
        commands: [
            (object) ['kind' => 'set_text', 'sheet_id' => 'grid', 'row' => 10, 'column' => 1, 'expected' => (object) ['text' => str_repeat('a', $exactLen)], 'value' => str_repeat('a', $exactLen + 1)],
        ],
    ));
    expect($setOver['state'])->toBe('committed');

    $tokensBeforeOver = $db->query('ai_read_tokens')->count();
    [$overPhp, $overHttp] = callRangePhpAndHttp($this, $fixture, $probeInput, 413, $rangeValidator);
    expect($overPhp->ok)->toBeFalse()
        ->and($overPhp->errorCode)->toBe(ErrorCode::LimitExceeded)
        ->and($overPhp->nextAction)->toBe(NextAction::Narrow)
        ->and($overHttp->json('result'))->toBeNull()
        ->and((string) $overHttp->getContent())->not->toContain('read_token')
        ->and($db->query('ai_read_tokens')->count())->toBe($tokensBeforeOver);
});

test('office.read verifies each calculated position even when only values were requested', function (): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);
    $fixture = new SheetCommandFixture($this->app, workbook: budgetV2Workbook());
    $state = $fixture->snapshot();
    $marker = new WorkbookMarker($state->epoch, $state->stateVersion, $state->content->contentHash());
    $owner = Mockery::mock(WorkbookOperations::class, WorkbookRangeReader::class);
    $owner->shouldReceive('readMarkedRange')->twice()
        ->withArgs(fn ($context, $node, $sheet, $range, $limit, $fields): bool => $node === $fixture->node->id
            && $sheet === 'grid' && $range === 'A1' && $fields === ['value', 'calculated_position'])
        ->andReturn(['marker' => $marker, 'ranges' => [(object) ['sheet_id' => 'grid', 'range' => 'A1', 'cells' => [
            (object) ['sheet_id' => 'grid', 'row' => 1, 'column' => 1, 'a1' => 'A1', 'value' => 45659, 'calculated_position' => $marker->position + 1],
        ]]]]);
    $this->app->instance(WorkbookOperations::class, $owner);
    $fixture->authorizeHttp();
    [$response, $http] = callRangePhpAndHttp($this, $fixture, [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'fields' => ['value']],
    ], 503);
    expect($response->errorCode)->toBe(ErrorCode::TemporarilyUnavailable);
    $http->assertJsonMissingPath('result');
});

test('office.read checks workbook access after collecting cells and keeps independent report access', function (bool $indexed, bool $http): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);
    $fixture = new SheetCommandFixture($this->app, workbook: budgetV2Workbook());
    $fixture->authorizeHttp();
    $state = $fixture->snapshot();
    if ($indexed) {
        expect(app(PublishCellProjection::class)->publish($fixture->node->id, $state->epoch, $state->stateVersion))->toBeTrue();
    }
    $report = Documents::in($fixture->drive)->create('Текстовый отчёт', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'report'], 'content' => [['type' => 'text', 'text' => 'Проверено']]]],
    ]);
    $fixture->revoke();
    $subject = Subject::ofModel($fixture->actor);
    $grant = $fixture->drive->access()->grant($fixture->node->id, new GrantInput($subject, RoleRegistry::READER));
    $fixture->drive->access()->grant($report->id, new GrantInput($subject, RoleRegistry::READER));

    $revoked = false;
    $revoke = static function () use ($fixture, $grant, &$revoked): void {
        $revoked = true;
        $fixture->drive->access()->revoke($fixture->node->id, $grant);
    };
    $runtime = app(WorkbookRuntime::class);
    $counted = Mockery::mock(WorkbookRuntime::class);
    $counted->shouldReceive('exchange')->times($indexed ? 0 : 1)->andReturnUsing(
        static function (stdClass $request) use ($runtime, $revoke): stdClass {
            $response = $runtime->exchange($request);
            $revoke();

            return $response;
        },
    );
    $this->app->instance(WorkbookRuntime::class, $counted);
    if ($indexed) {
        $schema = app(SchemaHelpers::class);
        $schema->dbConnection()->listen(static function (QueryExecuted $query) use ($schema, $revoke, &$revoked): void {
            if (! $revoked && str_contains($query->sql, $schema->table('sheets_projection_cells'))) {
                $revoke();
            }
        });
    }
    $input = ['selector' => (object) ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1']];
    if ($http) {
        $failed = $this->postJson('/api/vaulter-ai/v1/operations', [
            'version' => 1, 'operation' => 'office.read', 'input' => $input + ['resource_id' => $fixture->node->id],
        ], ['Authorization' => 'Bearer scenario-test-token'])->assertNotFound()->assertJsonPath('error.code', 'resource_unavailable')->json();
    } else {
        $failed = $fixture->call(OfficeOperation::Read, $input)->toArray();
        expect($failed['error']['code'])->toBe('resource_unavailable');
    }
    expect($revoked)->toBeTrue()->and($failed)->not->toHaveKey('result')
        ->and(json_encode($failed, JSON_THROW_ON_ERROR))->not->toContain('title', 'cells', 'marker', 'read_token');
    $readReport = $this->app->make(Office::class)->handle($fixture->context, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => $report->id, 'selector' => (object) ['kind' => 'text_block', 'block_id' => 'report'],
    ]));
    expect($readReport->ok)->toBeTrue()->and($readReport->result->data->segments[0]->text)->toBe('Проверено');
})->with([
    'index via Office SDK' => [true, false],
    'index via Office HTTP' => [true, true],
    'calculation via Office SDK' => [false, false],
    'calculation via Office HTTP' => [false, true],
]);

test('office.read retries an unavailable or timed out workbook calculation', function (int $transportStatus, string $transportBody, int $officeStatus, ErrorCode $code): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);
    $fixture = new SheetCommandFixture($this->app, workbook: budgetV2Workbook());
    $fixture->authorizeHttp();
    $input = ['selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1:B1']];
    $token = tempnam(sys_get_temp_dir(), 'office-runtime-test-');
    file_put_contents($token, 'test-runtime-token');
    try {
        $real = $this->app->make(WorkbookRuntime::class);
        Config::set('vaulter-sheets.runtime_url', 'http://sheets.test');
        Config::set('vaulter-sheets.runtime_token_file', $token);
        Http::preventStrayRequests();
        Http::fake(['sheets.test/v1/operations' => $transportStatus === 0
            ? Http::failedConnection()
            : static fn () => Http::response($transportBody, $transportStatus)]);
        $this->app->instance(WorkbookRuntime::class, $this->app->make(HttpWorkbookRuntime::class));
        [$problem, $http] = callRangePhpAndHttp($this, $fixture, $input, $officeStatus);
        expect($problem->errorCode)->toBe($code)->and($problem->retryable)->toBeTrue();
        $http->assertJsonMissingPath('result');

        Config::set('vaulter-sheets.runtime_url', null);
        $this->app->instance(WorkbookRuntime::class, $real);
        $this->app->forgetInstance(WorkbookOperations::class);
        [$retry] = callRangePhpAndHttp($this, $fixture, $input, 200);
        expect(array_column($retry->result->data->cells, 'a1'))->toBe(['A1', 'B1']);
    } finally {
        unlink($token);
    }
})->with([
    'disconnected' => [0, '', 503, ErrorCode::TemporarilyUnavailable],
    'HTML gateway timeout' => [504, '<h1>504 Gateway Timeout</h1>', 503, ErrorCode::TemporarilyUnavailable],
    'empty gateway timeout' => [504, '', 503, ErrorCode::TemporarilyUnavailable],
    'confirmed calculation timeout' => [504, '{"error":"calculation_timeout"}'."\n", 409, ErrorCode::CalculationPending],
]);

test('sheet_range enforces ACL isolation, after_receipt barriers, runtime corruption checks, and restore retry', function (): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);

    $fixture = new SheetCommandFixture($this->app, automatic: true, workbook: budgetV2Workbook());
    $fixture->authorizeHttp();
    $rangeValidator = new WireValidator(sheetRange: true);
    $cases = officeSheetCases();

    // Reader role CAN read sheet_range.
    $readerGrant = $fixture->downgradeToReader();
    [$readerOk] = callRangePhpAndHttp($this, $fixture, [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'A1:B2'],
    ], 200, $rangeValidator);
    expect($readerOk->ok)->toBeTrue();

    // Re-grant writer, create a real receipt via sheet.fill_formula@1.
    $fixture->drive->access()->revoke($fixture->drive->root()->id, $readerGrant);
    $writerGrant = $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::WRITER))->id;

    $tableReadInput = get_object_vars(json_decode(json_encode($cases['table_read_before_subtract']['input'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR));
    $tableRead = $fixture->call(OfficeOperation::Read, $tableReadInput);
    $prep = $fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@1',
        'read_token' => $tableRead->result->read_token,
        'arguments' => json_decode(json_encode($cases['prepare_subtract']['input']['arguments'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR),
    ]);
    $commit = $fixture->call(OfficeOperation::Commit, [
        'command_id' => 'range-acl-commit-1',
        'proposal_id' => $prep->result->proposal_id,
        'digest' => $prep->result->digest,
    ]);
    expect($commit->ok)->toBeTrue();
    $receiptId = $commit->result->receipt_id;

    // Accessible text document rejects sheet_range via TextReader (400 invalid_input);
    // standalone SheetResourceDirectory hides text documents uniformly (404 resource_unavailable).
    Config::set('vaulter-ai-documents.default_tenant_id', '61');
    $textDoc = Documents::in($fixture->drive)->create('Текстовый отчёт', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'p1'], 'content' => [['type' => 'text', 'text' => 'ok']]]],
    ]);
    $textRangeResp = $this->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1,
        'operation' => 'office.read',
        'input' => [
            'resource_id' => $textDoc->id,
            'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'A1'],
        ],
    ], ['Authorization' => 'Bearer scenario-test-token']);
    $textRangeResp->assertStatus(400);
    expect($textRangeResp->json('error.code'))->toBe('invalid_input');

    $realDir = $this->app->make(ResourceDirectory::class);
    $this->app->instance(ResourceDirectory::class, $this->app->make(SheetResourceDirectory::class));
    $this->app->forgetInstance(Read::class);
    $this->app->forgetInstance(DispatchOfficeOperation::class);
    $this->app->forgetInstance(Office::class);
    $standaloneTextResp = $this->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1,
        'operation' => 'office.read',
        'input' => [
            'resource_id' => $textDoc->id,
            'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'A1'],
        ],
    ], ['Authorization' => 'Bearer scenario-test-token']);
    $this->app->instance(ResourceDirectory::class, $realDir);
    $this->app->forgetInstance(Read::class);
    $this->app->forgetInstance(DispatchOfficeOperation::class);
    $this->app->forgetInstance(Office::class);
    $standaloneTextResp->assertStatus(404);
    expect($standaloneTextResp->json('error.code'))->toBe('resource_unavailable');

    $wrongTenantCtx = new CallContext('62', 'default', $fixture->context->effectiveSubject, 'sheets', driveId: $fixture->context->driveId, actor: $fixture->actor);
    $wrongTenant = $this->app->make(Office::class)->handle($wrongTenantCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => $fixture->node->id,
        'selector' => (object) ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'A1'],
    ]));
    expect($wrongTenant->ok)->toBeFalse()->and($wrongTenant->errorCode)->toBe(ErrorCode::ResourceUnavailable);

    // Revoke actor access -> 404 resource_unavailable without leaking cells or token.
    $fixture->drive->access()->revoke($fixture->drive->root()->id, $writerGrant);
    [$revokedPhp, $revokedHttp] = callRangePhpAndHttp($this, $fixture, [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'B2'],
    ], 404, $rangeValidator);
    expect($revokedPhp->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and((string) $revokedHttp->getContent())->not->toContain('1000')
        ->and((string) $revokedHttp->getContent())->not->toContain('read_token');

    // Re-grant writer for recovery and runtime failure checks.
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::WRITER));

    // Foreign/missing after_receipt -> 404 resource_unavailable.
    [$missingReceipt] = callRangePhpAndHttp($this, $fixture, [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'F2:F3'],
        'after_receipt' => 'rcpt-nonexistent',
    ], 404, $rangeValidator);
    expect($missingReceipt->errorCode)->toBe(ErrorCode::ResourceUnavailable);

    // Lagging owner marker behind after_receipt -> 409 calculation_pending (retryable: true, next_action: retry_read).
    $realOwner = $this->app->make(WorkbookOperations::class);
    $laggingOwner = new class($realOwner, $commit->result->marker->generation, max(0, $commit->result->marker->position - 1)) implements WorkbookOperations, WorkbookRangeReader
    {
        public function __construct(
            private readonly WorkbookOperations $inner,
            private readonly int $lagGen,
            private readonly int $lagPos,
        ) {}

        public function catalog(DriveContext $context, string $node): array
        {
            return $this->inner->catalog($context, $node);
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

        public function readMarkedRange(DriveContext $context, string $node, string $sheet, string $range, int $maxCells, array $fields = []): array
        {
            return [
                'marker' => new WorkbookMarker($this->lagGen, $this->lagPos, str_repeat('0', 64)),
                'ranges' => [],
            ];
        }
    };
    $this->app->instance(WorkbookOperations::class, $laggingOwner);
    [$laggingPhp] = callRangePhpAndHttp($this, $fixture, [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'F2:F3'],
        'after_receipt' => $receiptId,
    ], 409, $rangeValidator);
    $this->app->forgetInstance(WorkbookOperations::class);
    $this->app->forgetInstance(WorkbookRangeReader::class);
    expect($laggingPhp->errorCode)->toBe(ErrorCode::CalculationPending)
        ->and($laggingPhp->retryable)->toBeTrue()
        ->and($laggingPhp->nextAction)->toBe(NextAction::RetryRead);

    // Corrupted runtime frames -> 503 temporarily_unavailable (clear projection heads first so runtime executes).
    $schema = $this->app->make(SchemaHelpers::class);
    $schema->dbConnection()->table($schema->table('sheets_projection_heads'))->delete();
    $realRuntime = $this->app->make(WorkbookRuntime::class);
    foreach ([
        'wrong request_id' => static function (stdClass $response): void {
            $response->request_id = 'other-req';
        },
        'wrong source digest' => static function (stdClass $response): void {
            $response->calculation->source_sha256 = str_repeat('b', 64);
        },
        'incomplete cells' => static function (stdClass $response): void {
            array_pop($response->data->ranges[0]->cells);
        },
        'duplicate coordinates' => static function (stdClass $response): void {
            $response->data->ranges[0]->cells[1] = $response->data->ranges[0]->cells[0];
        },
        'wrong calculated_position' => static function (stdClass $response): void {
            $response->data->ranges[0]->cells[0]->calculated_position++;
        },
    ] as $label => $corrupt) {
        $mockRuntime = Mockery::mock(WorkbookRuntime::class);
        $mockRuntime->shouldReceive('exchange')->twice()->andReturnUsing(static function (stdClass $request) use ($realRuntime, $corrupt): stdClass {
            $response = $realRuntime->exchange($request);
            $corrupt($response);

            return RuntimeWire::response(json_encode($response, JSON_THROW_ON_ERROR)."\n", $request);
        });
        $this->app->instance(WorkbookRuntime::class, $mockRuntime);
        $this->app->forgetInstance(WorkbookOperations::class);
        $this->app->forgetInstance(WorkbookRangeReader::class);
        [$corruptPhp] = callRangePhpAndHttp($this, $fixture, [
            'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'F2:F3'],
        ], 503, $rangeValidator);
        expect($corruptPhp->errorCode)->toBe(ErrorCode::TemporarilyUnavailable, $label)
            ->and($corruptPhp->retryable)->toBeTrue($label);
    }

    // Restore during runtime read -> retries and returns consistent restored marker and cells;
    // then old after_receipt returns 409 generation_changed.
    $beforeRestore = $fixture->snapshot();
    $firstRevision = $beforeRestore->headRevisionId;
    $docs = Documents::in($fixture->drive->actingAs($fixture->actor));
    $restoredSnap = null;
    $firstReadValues = [];
    $reads = 0;

    $retryMock = Mockery::mock(WorkbookRuntime::class);
    $retryMock->shouldReceive('exchange')->andReturnUsing(function (stdClass $request) use ($realRuntime, $docs, $fixture, $firstRevision, &$restoredSnap, &$firstReadValues, &$reads): stdClass {
        $response = $realRuntime->exchange($request);
        if ($request->operation === 'read' && ! ($request->selector->sparse ?? false)) {
            $reads++;
            if ($reads === 1) {
                $firstReadValues = array_map(
                    static fn (stdClass $c): mixed => $c->value,
                    $response->data->ranges[0]->cells,
                );
                $restoredSnap = Event::fakeFor(
                    static fn () => $docs->restore($fixture->node->id, $firstRevision),
                    [DocumentContentUpdated::class, DocumentRestored::class],
                );
            }
        }

        return $response;
    });
    $this->app->instance(WorkbookRuntime::class, $retryMock);
    $this->app->forgetInstance(WorkbookOperations::class);
    $this->app->forgetInstance(WorkbookRangeReader::class);

    $afterRestore = $fixture->call(OfficeOperation::Read, [
        'selector' => (object) ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'F2:F3'],
    ]);
    $this->app->instance(WorkbookRuntime::class, $realRuntime);
    $this->app->forgetInstance(WorkbookOperations::class);
    $this->app->forgetInstance(WorkbookRangeReader::class);

    expect($afterRestore->ok)->toBeTrue()
        ->and($reads)->toBe(2)
        ->and($firstReadValues)->toBe([600, 550])
        ->and($restoredSnap)->not->toBeNull()
        ->and($afterRestore->result->marker->generation)->toBe($restoredSnap->epoch)
        ->and($afterRestore->result->marker->position)->toBe($restoredSnap->stateVersion)
        ->and($afterRestore->result->data->cells[0]->value)->toBeNull()
        ->and($afterRestore->result->data->cells[1]->value)->toBeNull();

    // Using an older-generation after_receipt now fails with 409 generation_changed.
    [$genChanged] = callRangePhpAndHttp($this, $fixture, [
        'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'F2:F3'],
        'after_receipt' => $receiptId,
    ], 409, $rangeValidator);
    expect($genChanged->errorCode)->toBe(ErrorCode::GenerationChanged)
        ->and($genChanged->nextAction)->toBe(NextAction::Reread);
});

<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Vaulter\Ai\Core\Actions\ResolveProposal;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\ReadTokens;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Workspace\ChatTools;
use Vaulter\Ai\Core\Workspace\ProposalDiffBuilder;
use Vaulter\Ai\Sheets\Host\DriveWorkbookOperations;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Sheets\Writing\SheetCommandOwner;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\Events\Documents\DocumentContentUpdated;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Sheets\Contracts\WorkbookOperations;
use Vaulter\Sheets\Contracts\WorkbookRuntime;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Projections\PublishCellProjection;
use Vaulter\Sheets\Projections\ReadCellProjection;
use Vaulter\Sheets\Support\WorkbookClock;
use Vaulter\ValueObjects\Access\ActorRef;

class AdditionOfficeTestCase extends OfficeTestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), VaulterCollaborationServiceProvider::class];
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('vaulter.modules.collaboration', true);
        $app['config']->set('vaulter.modules.sheets-realtime', true);
        $app['config']->set('vaulter-sheets.realtime.url', 'ws://localhost:3101');
        $app['config']->set('vaulter-collaboration.hub.issuer', 'http://localhost');
        $app['config']->set('vaulter-collaboration.hub.jwt_keys', ['realtime' => str_repeat('j', 32)]);
        $app['config']->set('vaulter-collaboration.hub.jwt_active_kid', 'realtime');
        $app['config']->set('vaulter-collaboration.hub.webhook_secret', str_repeat('w', 32));
    }
}

uses(AdditionOfficeTestCase::class);

function additionBudget(): array
{
    return json_decode(file_get_contents(__DIR__.'/Fixtures/budget-v2.json'), true, flags: JSON_THROW_ON_ERROR);
}

function additionSelector(?array $rows = ['jan', 'feb'], array $columns = ['rent', 'utilities', 'expenses']): stdClass
{
    return (object) [
        'kind' => 'sheet_table', 'sheet_id' => 'budget', 'table_id' => 'monthly',
        'columns' => $columns, ...($rows === null ? [] : ['row_ids' => $rows]),
    ];
}

function additionArguments(string $op = 'add', string $scope = 'fixed_members'): stdClass
{
    return (object) [
        'sheet_id' => 'budget', 'table_id' => 'monthly', 'scope' => $scope,
        'destination_column_id' => $op === 'subtract' ? 'balance' : 'expenses',
        'expression' => (object) [
            'op' => $op, 'left_column_id' => $op === 'subtract' ? 'income' : 'rent',
            'right_column_id' => $op === 'subtract' ? 'rent' : 'utilities',
        ],
    ];
}

function prepareAdditionInput(string $token, ?stdClass $arguments = null): array
{
    return ['command' => 'sheet.fill_formula@2', 'read_token' => $token, 'arguments' => $arguments ?? additionArguments()];
}

test('Budget computes 450/390 and 600/550 through approved Office commands, preserving March', function (bool $browser): void {
    $fixture = new SheetCommandFixture($this->app, automatic: false, workbook: additionBudget());
    $fixture->authorizeHttp();
    $call = function (OfficeOperation $operation, array $input) use ($fixture): array {
        return $this->postJson('/api/vaulter-ai/v1/operations', [
            'version' => 1, 'operation' => $operation->value,
            'input' => ['resource_id' => $fixture->node->id] + $input,
        ], ['Authorization' => 'Bearer scenario-test-token'])->assertOk()->json();
    };

    expect([$fixture->snapshot()->epoch, $fixture->snapshot()->stateVersion])->toBe([0, 1]);
    $describe = $call(OfficeOperation::Describe, ['command' => 'sheet.fill_formula@2']);
    $response = json_decode(json_encode($describe, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    expect((new WireValidator)->withSheetAddition()->isValidMessage($response))->toBeTrue();

    foreach ([
        ['sheet.fill_formula@2', 'add', ['rent', 'utilities', 'expenses'], ['=C2+D2', '=C3+D3'], [450, 390], 840],
        ['sheet.fill_formula@1', 'subtract', ['income', 'rent'], ['=B2-C2', '=B3-C3'], [600, 550], 1150],
    ] as [$command, $op, $columns, $formulas, $values, $sum]) {
        $read = $call(OfficeOperation::Read, ['selector' => additionSelector(columns: $columns)]);
        $prepared = $call(OfficeOperation::Prepare, [
            'command' => $command, 'read_token' => $read['result']['read_token'], 'arguments' => additionArguments($op),
        ])['result'];
        expect($prepared['targets'])->toBe(['jan', 'feb'])->and($prepared['approval'])->toBe('human');
        $plan = $this->app->make(Proposals::class)->find($fixture->context, $fixture->node->id, $prepared['proposal_id']);
        $diff = $this->app->make(ProposalDiffBuilder::class)->build($plan);
        if ($op === 'add') {
            expect($prepared['summary'])->toContain('E2, E3');
            expect($diff['formula_template'])->toBe('=C{row}+D{row}')
                ->and(array_column($diff['inputs'], 'expected_after'))->toBe([450, 390]);
        } else {
            expect($diff['formula_template'])->toBe('=B{row}-C{row}')
                ->and(array_column($diff['inputs'], 'expected_after'))->toBe([]);
        }

        $scope = new CommandScope($fixture->context, $fixture->node->id, 'budget-'.$op);
        $input = ['command_id' => $scope->commandId, 'proposal_id' => $prepared['proposal_id'], 'digest' => $prepared['digest']];
        expect($fixture->call(OfficeOperation::Commit, $input)->errorCode)->toBe(ErrorCode::ApprovalRequired);
        expect($this->app->make(ResolveProposal::class)->resolve(
            $scope, $prepared['proposal_id'], $prepared['digest'], $fixture->context, true,
        ))->toBeTrue();
        $receipt = $call(OfficeOperation::Commit, $input)['result'];
        expect($receipt['marker'])->toBe(['generation' => 0, 'position' => $op === 'add' ? 2 : 3]);
        foreach (['at_commit', 'current'] as $mode) {
            $verify = $call(OfficeOperation::Verify, ['receipt_id' => $receipt['receipt_id'], 'mode' => $mode])['result'];
            expect($verify['outcome'])->toBe('passed')
                ->and(array_column($verify['checks'], 'name'))->toBe(['row_ids', 'formulas', 'calculated_values', 'calculated_at', 'sum'])
                ->and($verify['checks'][1]['actual'])->toBe($formulas)
                ->and($verify['checks'][2]['actual'])->toBe($values)
                ->and($verify['checks'][4]['actual'])->toBe($sum);
        }
    }

    $this->actingAs($fixture->actor);
    $ranges = $this->getJson('/api/vaulter-sheets/v1/workbooks/'.$fixture->node->id.'/ranges?sheet_id=budget&range=E2:F4')->assertOk()->json('data.0.cells');
    expect(array_column($ranges, 'value'))->toBe([450, 600, 390, 550, 77, 88])
        ->and(array_column($ranges, 'formula'))->toBe(['=C2+D2', '=B2-C2', '=C3+D3', '=B3-C3', null, null]);
    if ($browser) {
        $fixture->assertColdReopen('budget');
    }
})->with(['HTTP range' => [false], 'cold Chromium' => [true]]);

test('recovers an owner receipt after response loss and verifies the applied coordinates after a structural shift', function (bool $insertRow): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new SheetCommandFixture($this->app, automatic: false, workbook: additionBudget());
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector()]);
    $proposal = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token));
    expect($proposal->ok)->toBeTrue();
    $p = $proposal->result;

    $catalog = $fixture->catalog();
    $operations = $fixture->drive->actingAs($fixture->actor)->extension(DriveWorkbookOperations::class);
    $shift = $operations->commit($fixture->node->id, new WorkbookCommand(
        'budget-structure', 'exact_base', $catalog['marker']->generation, $catalog['etag'], [
            (object) ['kind' => 'insert_column_before', 'sheet_id' => 'budget', 'column' => 3, 'count' => 1],
            ...($insertRow ? [(object) ['kind' => 'insert_row_before', 'sheet_id' => 'budget', 'row' => 3, 'count' => 1]] : []),
        ],
    ));
    expect($shift['state'])->toBe('committed');
    $feb = $insertRow ? 4 : 3;
    $marchRow = $feb + 1;
    expect($fixture->humanSetNumber('budget', $marchRow, 6, (object) ['number' => 77], 78)['state'])->toBe('committed');
    $scope = new CommandScope($fixture->context, $fixture->node->id, 'budget-lost-response');
    expect($this->app->make(ResolveProposal::class)->resolve($scope, $p->proposal_id, $p->digest, $fixture->context, true))->toBeTrue();
    $plan = $this->app->make(Proposals::class)->find($fixture->context, $fixture->node->id, $p->proposal_id)->plan;
    $lost = $this->app->make(SheetCommandOwner::class)->commit($scope, $plan);
    expect($lost->state)->toBe('committed');

    $ownerEvidence = $operations->verify($fixture->node->id, $scope->commandId);
    expect($ownerEvidence['checks']['formula_bindings']['rows'])->toEqual([
        ['row_id' => 'jan', 'row' => 2, 'left_column' => 4, 'right_column' => 5, 'destination_column' => 6],
        ['row_id' => 'feb', 'row' => $feb, 'left_column' => 4, 'right_column' => 5, 'destination_column' => 6],
    ]);
    expect($fixture->humanSetNumber('budget', 2, 6, (object) ['formula' => '=D2+E2'], 450)['state'])->toBe('committed');
    $position = $fixture->snapshot()->stateVersion;
    expect($lost->marker->position)->toBe(4)->and($position)->toBe(5);
    $status = $fixture->call(OfficeOperation::Status, ['command_id' => $scope->commandId]);
    $retry = $fixture->call(OfficeOperation::Commit, [
        'command_id' => $scope->commandId, 'proposal_id' => $p->proposal_id, 'digest' => $p->digest,
    ]);
    expect($status->result->receipt_id)->toBe($lost->receiptId)
        ->and($retry->result->receipt_id)->toBe($lost->receiptId)
        ->and($fixture->snapshot()->stateVersion)->toBe($position);

    $schema = $this->app->make(SchemaHelpers::class);
    expect($schema->dbConnection()->table($schema->table('sheets_commands'))
        ->where('document_id', $fixture->snapshot()->documentId)->where('command_id', $scope->commandId)->where('state', 'committed')->count())->toBe(1);

    $historical = $fixture->call(OfficeOperation::Verify, ['receipt_id' => $lost->receiptId, 'mode' => 'at_commit']);
    $current = $fixture->call(OfficeOperation::Verify, ['receipt_id' => $lost->receiptId, 'mode' => 'current']);
    expect($historical->result->outcome)->toBe('passed')
        ->and($historical->result->checks[1]->actual)->toBe(['=D2+E2', "=D{$feb}+E{$feb}"])
        ->and($current->result->outcome)->toBe('failed')
        ->and($current->result->checks[1]->passed)->toBeFalse()
        ->and($current->result->checks[2]->actual)->toBe([450, 390]);
    $march = $operations->readMarkedRange($fixture->node->id, 'budget', "F{$marchRow}:G{$marchRow}", 2);
    expect(array_column($march['ranges'][0]->cells, 'value'))->toBe([78, 88]);
    $schema->dbConnection()->table($schema->table('sheets_commands'))->where('command_id', $scope->commandId)
        ->update(['evidence_until' => '2000-01-01 00:00:00']);
    expect($fixture->call(OfficeOperation::Verify, ['receipt_id' => $lost->receiptId, 'mode' => 'at_commit'])->errorCode)
        ->toBe(ErrorCode::EvidenceUnavailable);
})->with(['columns only' => [false], 'rows and columns' => [true]]);

test('addition fails atomically when the sealed destination, operand, target, generation, or edit grant changes', function (string $change, ErrorCode $reason): void {
    $fixture = new SheetCommandFixture($this->app, workbook: additionBudget());
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector()]);
    $proposal = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token));
    expect($proposal->ok)->toBeTrue();
    $p = $proposal->result;
    $snapshot = $fixture->snapshot();
    match ($change) {
        'destination' => $fixture->humanSetNumber('budget', 2, 5, null, 450),
        'operand' => $fixture->humanSetNumber('budget', 2, 3, (object) ['number' => 400], 401),
        'row' => $fixture->removeTableRow('budget', 'monthly', 'jan'),
        'generation' => Documents::in($fixture->drive->actingAs($fixture->actor))->restore(
            $fixture->node->id, $snapshot->headRevisionId, $snapshot->stateVersion,
        ),
        'edit' => $fixture->downgradeToReader(),
    };
    $before = $fixture->snapshot();
    $result = $fixture->call(OfficeOperation::Commit, ['command_id' => 'add-refused-'.$change, 'proposal_id' => $p->proposal_id, 'digest' => $p->digest]);
    expect($result->errorCode)->toBe($reason)
        ->and($fixture->snapshot()->stateVersion)->toBe($before->stateVersion)
        ->and($fixture->snapshot()->content->contentHash())->toBe($before->content->contentHash());
})->with([
    ['destination', ErrorCode::PreconditionFailed], ['operand', ErrorCode::PreconditionFailed],
    ['row', ErrorCode::PreconditionFailed], ['generation', ErrorCode::GenerationChanged], ['edit', ErrorCode::ResourceUnavailable],
]);

test('addition requires explicit selected rows, complete columns, and a current typed token', function (): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);
    $fixture = new SheetCommandFixture($this->app, workbook: additionBudget());
    $officeDb = $this->app->make(OfficeDatabase::class);
    $before = $officeDb->query('ai_proposals')->where('resource_id', $fixture->node->id)->count();

    foreach ([
        [additionSelector(null), [], ErrorCode::InvalidInput],
        [additionSelector(columns: ['rent', 'utilities']), [], ErrorCode::PreconditionFailed],
        [additionSelector(), ['limit' => 1], ErrorCode::PreconditionFailed],
        [(object) ['kind' => 'sheet_catalog'], [], ErrorCode::PreconditionFailed],
        [(object) ['kind' => 'sheet_range', 'sheet_id' => 'budget', 'range' => 'C2:E3'], [], ErrorCode::PreconditionFailed],
    ] as [$selector, $options, $reason]) {
        $read = $fixture->call(OfficeOperation::Read, ['selector' => $selector] + $options);
        expect($read->ok)->toBeTrue(json_encode($read->toArray(), JSON_THROW_ON_ERROR));
        expect($fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token))->errorCode)->toBe($reason);
    }

    $repeat = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector(['jan', 'jan'])]);
    expect($repeat->errorCode)->toBe(ErrorCode::InvalidInput);

    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector(columns: ['rent', 'utilities', 'expenses', 'income'])]);
    $token = $read->result->read_token;
    $foreign = new SheetCommandFixture($this->app, workbook: additionBudget());
    expect($foreign->call(OfficeOperation::Prepare, prepareAdditionInput($token))->errorCode)->toBe(ErrorCode::ResourceUnavailable);
    foreach ([additionArguments('subtract'), additionArguments(scope: 'current_rows')] as $arguments) {
        expect($fixture->call(OfficeOperation::Prepare, prepareAdditionInput($token, $arguments))->errorCode)->toBe(ErrorCode::InvalidInput);
    }
    expect($fixture->call(OfficeOperation::Prepare, ['command' => 'sheet.fill_formula@1'] + prepareAdditionInput($token))->errorCode)->toBe(ErrorCode::InvalidInput);

    $tokens = $this->app->make(ReadTokens::class);
    $current = $tokens->verify($fixture->context, $token, $fixture->node->id);
    $oldDependencies = $current->dependencies;
    unset($oldDependencies['row_contents']);
    $oldToken = $tokens->issue($fixture->context, $fixture->node->id, new ReadPage(
        $current->marker, new stdClass, false, null, 'sheet_table', $current->schemaRevision, true, $oldDependencies,
    ), 600);
    expect($fixture->call(OfficeOperation::Prepare, prepareAdditionInput($oldToken))->errorCode)->toBe(ErrorCode::PreconditionFailed)
        ->and($officeDb->query('ai_proposals')->where('resource_id', $fixture->node->id)->count())->toBe($before);
    expect($fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@1', 'read_token' => $oldToken, 'arguments' => additionArguments('subtract'),
    ])->ok)->toBeTrue();

    $catalog = $fixture->catalog();
    $ops = $fixture->drive->actingAs($fixture->actor)->extension(DriveWorkbookOperations::class);
    expect($ops->commit($fixture->node->id, new WorkbookCommand(
        'same-value-new-formula', 'exact_base', $catalog['marker']->generation, $catalog['etag'], [
            (object) ['kind' => 'set_formula', 'sheet_id' => 'budget', 'row' => 2, 'column' => 3, 'expected' => (object) ['number' => 400], 'formula' => '=200+200'],
        ],
    ))['state'])->toBe('committed');
    expect($fixture->call(OfficeOperation::Prepare, prepareAdditionInput($token))->errorCode)->toBe(ErrorCode::PreconditionFailed);
    $newRead = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector()]);
    expect($fixture->call(OfficeOperation::Prepare, prepareAdditionInput($newRead->result->read_token))->ok)->toBeTrue();
    expect($fixture->humanSetNumber('budget', 2, 5, null, 450)['state'])->toBe('committed');
    expect($fixture->call(OfficeOperation::Prepare, prepareAdditionInput($newRead->result->read_token))->errorCode)->toBe(ErrorCode::PreconditionFailed);
});

test('addition enforces the independent target ceiling for complete selections of 1, 20 and 21 rows', function (): void {
    Config::set('vaulter-ai.limits.read_max_rows', 21);
    $budget = additionBudget();
    for ($row = 5; $row <= 21 + 1; $row++) {
        $budget['tables'][0]['rows'][] = ['row_id' => 'row-'.$row, 'row' => $row];
        $budget['native']['sheets']['budget']['cellData'][$row - 1] = [2 => ['t' => 2, 'v' => 400], 3 => ['t' => 2, 'v' => 50]];
    }
    $fixture = new SheetCommandFixture($this->app, workbook: $budget);
    $rows = array_column($budget['tables'][0]['rows'], 'row_id');
    foreach ([1, 20, 21] as $count) {
        $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector(array_slice($rows, 0, $count)), 'limit' => $count]);
        expect($read->ok)->toBeTrue()->and($read->result->truncated)->toBeFalse();
        $proposal = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token));
        if ($count === 21) {
            expect($proposal->errorCode)->toBe(ErrorCode::LimitExceeded);
        } else {
            expect($proposal->result->targets)->toBe(array_slice($rows, 0, $count));
        }
    }
    expect($this->app->make(OfficeDatabase::class)->query('ai_proposals')->count())->toBe(2);
});

test('addition rejects non-numeric typed operands', function (array $operand): void {
    $budget = additionBudget();
    $budget['native']['sheets']['budget']['cellData'][1][2] = $operand;
    $fixture = new SheetCommandFixture($this->app, workbook: $budget);
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector()]);
    expect($read->ok)->toBeTrue();
    expect($fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token))->errorCode)->toBe(ErrorCode::UnsupportedContent);
})->with([
    'boolean' => [['t' => 3, 'v' => 1]],
    'numeric text' => [['t' => 1, 'v' => '400']],
    'formula error' => [['f' => '=1/0']],
]);

test('authorized editors get snapshot formula commands, journal rejects them, and viewer ACL wins', function (bool $legacy): void {
    $fixture = new SheetCommandFixture($this->app, automatic: false, workbook: additionBudget());
    $fixture->authorizeHttp();
    Bus::fake([DispatchApprovedCommand::class]);
    $this->actingAs($fixture->actor);
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector(columns: ['rent', 'utilities', 'expenses', 'income'])]);
    $token = $read->result->read_token;
    $pending = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($token))->result;
    $scope = new CommandScope($fixture->context, $fixture->node->id, 'add-in-journal');
    expect($pending->approval)->toBe('human')
        ->and($this->app->make(ResolveProposal::class)->resolve($scope, $pending->proposal_id, $pending->digest, $fixture->context, true))->toBeTrue();
    $tools = $this->app->make(ChatTools::class);
    $catalog = $tools->catalog($fixture->context, [$fixture->node->id]);
    expect(array_keys($catalog['office_describe']['commands'][$fixture->node->id]))->toBe([
        'sheet.fill_formula@1', 'sheet.fill_formula@2',
    ]);

    expect((new WireValidator)->isValidToolArguments(
        (object) (['resource_id' => $fixture->node->id] + prepareAdditionInput($token)),
        $catalog['office_prepare']['input_schema'],
    ))->toBeTrue();

    $workbookUrl = '/api/vaulter-sheets/v1/workbooks/'.$fixture->node->id;
    $this->putJson($workbookUrl.'/realtime/profile', ['mode' => 'journal'], ['If-Match' => $fixture->catalog()['etag']])->assertOk();
    if ($legacy) {
        $owner = $this->app->make(WorkbookOperations::class);
        $previous = Mockery::mock(WorkbookOperations::class);
        $previous->shouldReceive('catalog')->andReturnUsing($owner->catalog(...));
        $previous->shouldReceive('status')->andReturnUsing($owner->status(...));
        $this->app->instance(WorkbookOperations::class, $previous);
    }
    $baseline = $fixture->snapshot();
    $schema = $this->app->make(SchemaHelpers::class);
    $db = $schema->dbConnection();
    $ownerCommands = $db->table($schema->table('sheets_commands'))->where('document_id', $baseline->documentId);
    $journal = $db->table($schema->table('collaboration_updates'));
    $journalCount = $journal->count();
    $callHttp = fn (OfficeOperation $operation, array $input) => $this->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1, 'operation' => $operation->value, 'input' => ['resource_id' => $fixture->node->id] + $input,
    ], ['Authorization' => 'Bearer scenario-test-token']);
    expect($ownerCommands->count())->toBe(0);
    foreach (['sheet.fill_formula@1' => 'subtract', 'sheet.fill_formula@2' => 'add'] as $command => $op) {
        expect($fixture->call(OfficeOperation::Describe, ['command' => $command])->errorCode)->toBe(ErrorCode::UnsupportedContent)
            ->and($fixture->call(OfficeOperation::Prepare, [
                'command' => $command, 'read_token' => $token, 'arguments' => additionArguments($op),
            ])->errorCode)->toBe(ErrorCode::UnsupportedContent);
        $callHttp(OfficeOperation::Describe, ['command' => $command])->assertUnprocessable()->assertJsonPath('error.code', 'unsupported_content');
        $callHttp(OfficeOperation::Prepare, ['command' => $command, 'read_token' => $token, 'arguments' => additionArguments($op)])
            ->assertUnprocessable()->assertJsonPath('error.code', 'unsupported_content');
    }
    expect($tools->catalog($fixture->context, [$fixture->node->id]))->not->toHaveKey('office_describe');
    $callHttp(OfficeOperation::Commit, [
        'command_id' => $scope->commandId, 'proposal_id' => $pending->proposal_id, 'digest' => $pending->digest,
    ])->assertUnprocessable()->assertJsonPath('error.code', 'unsupported_content');
    $after = $fixture->snapshot();
    expect([$after->epoch, $after->stateVersion, $after->content->contentHash()])
        ->toBe([$baseline->epoch, $baseline->stateVersion, $baseline->content->contentHash()])
        ->and($ownerCommands->count())->toBe(0)
        ->and($journal->count())->toBe($journalCount);

    $fixture->downgradeToReader();
    foreach (['sheet.fill_formula@1' => 'subtract', 'sheet.fill_formula@2' => 'add'] as $command => $op) {
        expect($fixture->call(OfficeOperation::Describe, ['command' => $command])->errorCode)->toBe(ErrorCode::ResourceUnavailable)
            ->and($fixture->call(OfficeOperation::Prepare, ['command' => $command] + prepareAdditionInput($token, additionArguments($op)))->errorCode)
            ->toBe(ErrorCode::ResourceUnavailable);
        $callHttp(OfficeOperation::Describe, ['command' => $command])->assertNotFound()->assertJsonPath('error.code', 'resource_unavailable');
        $callHttp(OfficeOperation::Prepare, ['command' => $command, 'read_token' => $token, 'arguments' => additionArguments($op)])
            ->assertNotFound()->assertJsonPath('error.code', 'resource_unavailable');
    }
})->with(['addition owner' => [false], 'legacy owner' => [true]]);

test('office.read uses the exact journal projection during Node outage and waits for the delayed projection', function (): void {
    Config::set('vaulter-ai-sheets.range_read.enabled', true);
    Config::set('vaulter-ai.profiles.sheets.additional_read_selectors', ['sheet_range']);
    $fixture = new SheetCommandFixture($this->app, workbook: additionBudget());
    $fixture->authorizeHttp();
    $this->actingAs($fixture->actor);
    $this->app->instance(HostUserResolver::class, new class($fixture->actor) implements HostUserResolver
    {
        public function __construct(private readonly TestActor $actor) {}

        public function find(ActorRef $principal): ?Authorizable
        {
            return (string) $principal->id === (string) $this->actor->getKey() ? $this->actor : null;
        }
    });
    $runtimeCommand = config('vaulter-sheets.runtime_command');
    $runtime = app(WorkbookRuntime::class);
    $calls = 0;
    $counted = Mockery::mock(WorkbookRuntime::class);
    $counted->shouldReceive('exchange')->andReturnUsing(static function (stdClass $request) use ($runtime, &$calls): stdClass {
        $calls++;

        return $runtime->exchange($request);
    });
    $this->app->instance(WorkbookRuntime::class, $counted);
    $keyFile = tempnam(sys_get_temp_dir(), 'office-journal-owner-');
    $ownerKey = str_repeat('o', 32);
    file_put_contents($keyFile, $ownerKey);
    Config::set('vaulter-sheets.realtime.owner_token_file', $keyFile);
    try {
        $url = '/api/vaulter-sheets/v1/workbooks/'.$fixture->node->id;
        $this->putJson($url.'/realtime/profile', ['mode' => 'journal'], ['If-Match' => $fixture->catalog()['etag']])->assertOk();
        $session = $this->postJson($url.'/realtime/session')->assertOk()->json('data');
        $headers = ['X-Vaulter-Sheets-Owner' => $ownerKey, 'Authorization' => 'Bearer '.$session['token']];
        $owner = ['room' => $session['options']['room'], 'owner_id' => (string) Str::uuid()];
        $port = '/api/vaulter-sheets/v1/realtime/owner/';
        $load = $this->postJson($port.'acquire', $owner, $headers)->assertOk()->json();
        $append = fn (int $seq, array $expected, int $value) => $this->postJson($port.'append', $owner + [
            'owner_fence' => $load['owner_fence'], 'base_seq' => $seq, 'if_match' => $load['etag'],
            'intent' => [
                'command_id' => 'change-a1-'.$seq, 'expected_generation' => $session['generation'], 'policy' => 'rebase_cells',
                'commands' => [[
                    'kind' => 'set_number', 'sheet_id' => 'grid', 'row' => 1, 'column' => 1, 'expected' => $expected, 'value' => $value,
                ]],
            ],
        ], $headers)->assertOk();
        $office = fn () => $this->postJson('/api/vaulter-ai/v1/operations', [
            'version' => 1, 'operation' => 'office.read', 'input' => [
                'resource_id' => $fixture->node->id,
                'selector' => ['kind' => 'sheet_range', 'sheet_id' => 'grid', 'range' => 'A1', 'fields' => ['value']],
            ],
        ], ['Authorization' => 'Bearer scenario-test-token']);

        $committed = $append(0, ['number' => 45659], 71);
        $before = $calls;
        Config::set('vaulter-sheets.runtime_command', ['no-sheets-runtime-test-fixture']);
        $office()->assertOk()->assertJsonPath('result.data.cells.0.value', 71)
            ->assertJsonPath('result.marker.position', $committed->json('marker.position'));
        expect($calls - $before)->toBe(0);

        Config::set('vaulter-sheets.runtime_command', $runtimeCommand);
        $next = Event::fakeFor(fn () => $append(1, ['number' => 71], 72), [DocumentContentUpdated::class]);
        $before = $calls;
        Config::set('vaulter-sheets.runtime_command', ['no-sheets-runtime-test-fixture']);
        $office()->assertStatus(503)->assertJsonPath('error.code', 'temporarily_unavailable')->assertJsonMissingPath('result');
        expect($calls - $before)->toBe(1);

        Config::set('vaulter-sheets.runtime_command', $runtimeCommand);
        $this->artisan('vaulter:relay', ['--once' => true, '--consumer' => PublishCellProjection::ID])->assertSuccessful();
        $before = $calls;
        $office()->assertOk()->assertJsonPath('result.data.cells.0.value', 72)
            ->assertJsonPath('result.marker.position', $next->json('marker.position'));
        expect($calls - $before)->toBe(0);
    } finally {
        unlink($keyFile);
    }
});

test('reports the owner lease as running in Office and recovers one receipt after losing the response', function (): void {
    $fixture = new SheetCommandFixture($this->app, workbook: additionBudget());
    $this->actingAs($fixture->actor);
    $fixture->authorizeHttp();
    $base = $fixture->snapshot();
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector()]);
    $proposal = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token))->result;
    $id = 'p35-office-lease';
    $input = ['command_id' => $id, 'proposal_id' => $proposal->proposal_id, 'digest' => $proposal->digest];
    $schema = $this->app->make(SchemaHelpers::class);
    $db = $schema->dbConnection();
    $ledger = $db->table($schema->table('sheets_commands'))->where('command_id', $id);
    $runtime = app(WorkbookRuntime::class);
    $tokens = [];
    $counted = Mockery::mock(WorkbookRuntime::class);
    $counted->shouldReceive('exchange')->andReturnUsing(static function (stdClass $request) use ($runtime, $ledger, $db, &$tokens): stdClass {
        $result = $runtime->exchange($request);
        if ($request->operation === 'apply') {
            expect($db->transactionLevel())->toBe(0);
            $tokens[] = (clone $ledger)->value('worker_token');
            Fiber::suspend(count($tokens));
        }

        return $result;
    });
    $this->app->instance(WorkbookRuntime::class, $counted);
    $this->app->forgetInstance(WorkbookOperations::class);
    $a = new Fiber(fn () => $fixture->call(OfficeOperation::Commit, $input));
    expect($a->start())->toBe(1);
    $claim = (clone $ledger)->first();
    $expiredAt = WorkbookClock::futureTimestamp($db, -1);
    expect($ledger->update(['lease_until' => $expiredAt]))->toBe(1)
        ->and((clone $ledger)->where('lease_until', '<=', WorkbookClock::nowExpr($db))->exists())->toBeTrue();

    expect(json_decode($claim->intent, true, flags: JSON_THROW_ON_ERROR))->toBe(['guarded' => true]);
    $url = '/api/vaulter-sheets/v1/workbooks/'.$fixture->node->id;
    $unguarded = [
        'command_id' => $id,
        'policy' => 'exact_base',
        'expected_generation' => $base->epoch,
        'commands' => [['kind' => 'delete_sheet', 'sheet_id' => 'budget']],
    ];
    $ifMatch = ['If-Match' => '"'.$fixture->node->id.'.'.$base->epoch.'.'.$base->stateVersion.'"'];
    $this->postJson($url.'/commands', $unguarded, $ifMatch)->assertStatus(409);
    $b = new Fiber(fn () => $fixture->call(OfficeOperation::Commit, $input));
    expect($b->start())->toBe(2)
        ->and($tokens[0])->toBe($claim->worker_token)
        ->and($tokens[1])->toBeString()->not->toBe($tokens[0]);

    $a->resume();
    $running = ['command_id' => $id, 'state' => 'running'];
    expect($a->getReturn()->toArray()['result'])->toBe($running);
    $retry = $fixture->call(OfficeOperation::Commit, $input);
    $status = $fixture->call(OfficeOperation::Status, ['command_id' => $id]);
    expect($retry->ok)->toBeTrue()->and($retry->toArray()['result'])->toBe($running)
        ->and($status->ok)->toBeTrue()->and($status->toArray()['result'])->toBe($running)
        ->and((clone $ledger)->value('worker_token'))->toBe($tokens[1])
        ->and((clone $ledger)->value('fingerprint'))->toBe($claim->fingerprint)
        ->and($ledger->count())->toBe(1)
        ->and((clone $ledger)->where('state', 'committed')->count())->toBe(0)
        ->and($fixture->snapshot()->stateVersion)->toBe($base->stateVersion)
        ->and($fixture->snapshot()->content->contentHash())->toBe($base->content->contentHash());
    $this->postJson($url.'/commands', $unguarded, $ifMatch)->assertStatus(409);
    $this->getJson($url.'/commands/'.$id)->assertAccepted()->assertExactJson(['data' => $running]);
    $grid = $url.'/ranges?sheet_id=budget&range=E2:F4';
    $before = $this->getJson($grid)->assertOk()->json('data.0.cells');
    expect(array_column($before, 'value'))->toBe([null, null, null, null, 77, 88]);

    $b->resume(); // Deliberately discard the successful delivery from worker B.
    expect($b->isTerminated())->toBeTrue()
        ->and((clone $ledger)->where('state', 'committed')->count())->toBe(1);
    $settled = $fixture->call(OfficeOperation::Status, ['command_id' => $id])->toArray()['result'];
    expect($settled)->toBe([
        'command_id' => $id, 'state' => 'committed', 'receipt_id' => (clone $ledger)->value('receipt_id'),
        'marker' => ['generation' => $base->epoch, 'position' => $base->stateVersion + 1],
    ]);
    expect($fixture->call(OfficeOperation::Commit, $input)->toArray()['result'])->toBe($settled);
    $this->postJson($url.'/commands', $unguarded, $ifMatch)->assertStatus(409);
    $after = $this->getJson($grid)->assertOk()->json('data.0.cells');
    expect(array_column($after, 'value'))->toBe([450, null, 390, null, 77, 88])->and($tokens)->toHaveCount(2);
});

test('addition preserves positional expectations for reserved IDs and doubles a repeated operand', function (bool $reserved): void {
    $budget = additionBudget();
    $budget['native']['sheets']['budget']['cellData'][1][2] = ['f' => '=200+200'];
    if ($reserved) {
        $budget['tables'][0]['columns'][2]['column_id'] = 'left';
        $budget['tables'][0]['columns'][3]['column_id'] = 'right';
    }
    $fixture = new SheetCommandFixture($this->app, workbook: $budget);
    $selection = $reserved ? ['right', 'left', 'expenses'] : ['rent', 'expenses'];
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector(['jan'], $selection)]);
    expect($read->ok)->toBeTrue();
    $arguments = additionArguments();
    $arguments->expression->left_column_id = $selection[0];
    $arguments->expression->right_column_id = $reserved ? 'left' : 'rent';
    $prepared = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token, $arguments));
    expect($prepared->ok)->toBeTrue();
    $commit = $fixture->call(OfficeOperation::Commit, [
        'command_id' => 'add-id-variants', 'proposal_id' => $prepared->result->proposal_id, 'digest' => $prepared->result->digest,
    ]);
    expect($commit->ok)->toBeTrue();
    $verify = $fixture->call(OfficeOperation::Verify, ['receipt_id' => $commit->result->receipt_id, 'mode' => 'at_commit']);
    expect($verify->result->outcome)->toBe('passed')
        ->and($verify->result->checks[1]->actual)->toBe([$reserved ? '=D2+C2' : '=C2+C2'])
        ->and($verify->result->checks[2]->actual)->toBe([$reserved ? 450 : 800]);
})->with(['reserved IDs' => [true], 'ordinary repeated ID' => [false]]);

test('addition distinguishes a spill operand from a literal or formula with the same value', function (?array $source, ?int $literal, ?string $formula, bool $projected): void {
    $budget = additionBudget();
    if ($source === null) {
        $budget['native']['sheets']['budget']['cellData'][1][2] = ['f' => '=SEQUENCE(3)'];
        unset($budget['native']['sheets']['budget']['cellData'][2][2], $budget['native']['sheets']['budget']['cellData'][3][2]);
    } else {
        $budget['native']['sheets']['budget']['cellData'][3][2] = $source;
    }
    $fixture = new SheetCommandFixture($this->app, workbook: $budget);
    $fixture->authorizeHttp();
    $state = $fixture->snapshot();
    $projection = $this->app->make(ReadCellProjection::class);
    expect($projection->ready($state->documentId))->toBeNull();
    if ($projected) {
        expect($this->app->make(PublishCellProjection::class)->publish($fixture->node->id, $state->epoch, $state->stateVersion))->toBeTrue()
            ->and($projection->ready($state->documentId))->not->toBeNull();
    }

    $ops = $fixture->drive->actingAs($fixture->actor)->extension(DriveWorkbookOperations::class);
    $cell = $ops->readMarkedRange($fixture->node->id, 'budget', 'C4', 1)['ranges'][0]->cells[0];

    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector(['mar'])]);
    expect($read->ok)->toBeTrue();
    $response = $this->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1, 'operation' => OfficeOperation::Prepare->value,
        'input' => ['resource_id' => $fixture->node->id] + prepareAdditionInput($read->result->read_token),
    ], ['Authorization' => 'Bearer scenario-test-token']);
    if ($source === null) {
        $response->assertUnprocessable()->assertJsonPath('error.code', 'unsupported_content');
        expect([$cell->formula, $cell->literal, $cell->value])->toBe([$formula, $literal, 3]);

        return;
    }

    $response->assertOk();
    expect([$cell->formula, $cell->literal, $cell->value])->toBe([$formula, $literal, 3]);
    $commit = $fixture->call(OfficeOperation::Commit, [
        'command_id' => 'add-owned-operand', 'proposal_id' => $response->json('result.proposal_id'), 'digest' => $response->json('result.digest'),
    ]);
    expect($commit->ok)->toBeTrue();
    $verify = $fixture->call(OfficeOperation::Verify, ['receipt_id' => $commit->result->receipt_id, 'mode' => 'at_commit']);
    expect($verify->result->outcome)->toBe('passed')
        ->and($verify->result->checks[4]->actual)->toBe(33);
})->with([
    'spill from SEQUENCE' => [null, null, null],
    'numeric literal' => [['t' => 2, 'v' => 3], 3, null],
    'formula' => [['f' => '=1+2'], null, '=1+2'],
])->with(['runtime read' => [false], 'ready projection' => [true]]);

test('both verification modes preserve finite sums with large operands', function (array $rents, array $rowIds, int|float $expectedSum, array $utilities = [], bool $publishProjection = true): void {
    $budget = array_replace_recursive(additionBudget(), [
        'tables' => [['rows' => [3 => ['row_id' => 'apr', 'row' => 5]]]],
    ]);
    foreach ($rents as $index => $rent) {
        $row = $index + 1;
        $budget['native']['sheets']['budget']['cellData'][$row][2] = ['t' => 2, 'v' => $rent];
        $budget['native']['sheets']['budget']['cellData'][$row][3] = ['t' => 2, 'v' => $utilities[$index] ?? 0];
    }
    $fixture = new SheetCommandFixture($this->app, workbook: $budget);
    $fixture->authorizeHttp();
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector($rowIds)]);
    expect($read->ok)->toBeTrue();
    $prepare = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token));
    expect($prepare->ok)->toBeTrue();
    $commit = $fixture->call(OfficeOperation::Commit, [
        'command_id' => 'add-large-finite-sum', 'proposal_id' => $prepare->result->proposal_id, 'digest' => $prepare->result->digest,
    ]);
    expect($commit->ok)->toBeTrue();

    $state = $fixture->snapshot();
    $projection = $this->app->make(ReadCellProjection::class);
    $schema = $this->app->make(SchemaHelpers::class);
    $schema->dbConnection()->table($schema->table('sheets_projection_heads'))->where('document_id', $state->documentId)->delete();
    expect($projection->ready($state->documentId))->toBeNull();

    $modes = ['receipt' => 'at_commit', 'runtime' => 'current'];
    if ($publishProjection) {
        $modes['projection'] = 'current';
    }
    foreach ($modes as $source => $mode) {
        if ($source === 'projection') {
            expect($this->app->make(PublishCellProjection::class)->publish($fixture->node->id, $state->epoch, $state->stateVersion))->toBeTrue()
                ->and($projection->ready($state->documentId))->not->toBeNull();
        }
        $this->postJson('/api/vaulter-ai/v1/operations', [
            'version' => 1, 'operation' => OfficeOperation::Verify->value,
            'input' => ['resource_id' => $fixture->node->id, 'receipt_id' => $commit->result->receipt_id, 'mode' => $mode],
        ], ['Authorization' => 'Bearer scenario-test-token'])->assertOk()
            ->assertJsonPath('result.marker', ['generation' => $state->epoch, 'position' => $state->stateVersion])
            ->assertJsonPath('result.outcome', 'passed')
            ->assertJsonPath('result.checks.4.name', 'sum')
            ->assertJsonPath('result.checks.4.passed', true)
            ->assertJsonPath('result.checks.4.actual', $expectedSum);
    }
})->with([
    'exact sum within the PHP integer limit' => [[5e18, 1], ['jan', 'feb'], 5000000000000000001],
    'sum above the PHP integer limit' => [[5e18, 5e18], ['jan', 'feb'], 1e19],
    'small term between cancelling large terms' => [[5e18, 1, -5e18], ['jan', 'feb', 'mar'], 1],
    'canonical decimal differs from the binary integer' => [[2e17, 1], ['jan', 'feb'], 50000000000000031, [-1.4999999999999997e17, 0]],
    'positive intermediate overflow' => [[5e18, 5e18, -5e18, 1], ['jan', 'feb', 'mar', 'apr'], 5000000000000000001],
    'same terms with earlier cancellation' => [[5e18, -5e18, 5e18, 1], ['jan', 'feb', 'mar', 'apr'], 5000000000000000001],
    'cancellation near the PHP integer limit' => [[9223372036854775000, 1001, -9223372036854774000], ['jan', 'feb', 'mar'], 2001],
    'negative intermediate overflow' => [[-5e18, -5e18, 5e18, -1], ['jan', 'feb', 'mar', 'apr'], -5000000000000000001],
    'exact minimum PHP integer' => [[-9223372036854775000, -808], ['jan', 'feb'], PHP_INT_MIN],
    'cancellation across the PHP integer limit' => [[9223372036854776000.0, -9223372036854775000], ['jan', 'feb'], 1000],
    // PostgreSQL jsonb expands 1e308 in stored snapshots to an integer token that the Sheets projector rejects.
    'scientific notation with intermediate floating-point overflow' => [[1e308, 1e308, -1e308, -1e308], ['jan', 'feb', 'mar', 'apr'], 0, [], false],
]);

test('addition accepts a fresh token for cells above the safe integer limit', function (array $operand, int $expectedSum, ?int $destination = null): void {
    $budget = additionBudget();
    $budget['native']['sheets']['budget']['cellData'][1][2] = $operand;
    $budget['native']['sheets']['budget']['cellData'][1][3] = ['t' => 2, 'v' => 0];
    if ($destination !== null) {
        $budget['native']['sheets']['budget']['cellData'][1][4] = ['t' => 2, 'v' => $destination];
    }
    $fixture = new SheetCommandFixture($this->app, workbook: $budget);
    $fixture->authorizeHttp();
    $call = function (OfficeOperation $operation, array $input) use ($fixture): array {
        return $this->postJson('/api/vaulter-ai/v1/operations', [
            'version' => 1, 'operation' => $operation->value,
            'input' => ['resource_id' => $fixture->node->id] + $input,
        ], ['Authorization' => 'Bearer scenario-test-token'])->assertOk()->json('result');
    };

    $read = $call(OfficeOperation::Read, ['selector' => additionSelector(['jan'])]);
    $prepared = $call(OfficeOperation::Prepare, prepareAdditionInput($read['read_token']));
    $committed = $call(OfficeOperation::Commit, [
        'command_id' => 'add-unsafe-integer-operand', 'proposal_id' => $prepared['proposal_id'], 'digest' => $prepared['digest'],
    ]);
    expect($committed['state'])->toBe('committed');
    foreach (['at_commit', 'current'] as $mode) {
        $verified = $call(OfficeOperation::Verify, ['receipt_id' => $committed['receipt_id'], 'mode' => $mode]);
        expect($verified['outcome'])->toBe('passed')
            ->and($verified['checks'][4]['actual'])->toBe($expectedSum);
    }
})->with([
    'literal 2^53' => [['t' => 2, 'v' => 9007199254740992], 9007199254740992],
    'formula computing a large integer' => [['f' => '=50000000000000000+32'], 50000000000000030],
    'replacing a large destination literal' => [['t' => 2, 'v' => 400], 400, -9007199254740992],
]);

test('addition rejects a non-finite verification sum at prepare even when each result is finite', function (): void {
    $budget = additionBudget();
    foreach ([1, 2] as $row) {
        $budget['native']['sheets']['budget']['cellData'][$row][2] = ['t' => 2, 'v' => 1e308];
        $budget['native']['sheets']['budget']['cellData'][$row][3] = ['t' => 2, 'v' => 0];
    }
    $fixture = new SheetCommandFixture($this->app, workbook: $budget);
    $fixture->authorizeHttp();
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector()]);
    expect($read->ok)->toBeTrue();
    $this->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1, 'operation' => OfficeOperation::Prepare->value,
        'input' => ['resource_id' => $fixture->node->id] + prepareAdditionInput($read->result->read_token),
    ], ['Authorization' => 'Bearer scenario-test-token'])->assertUnprocessable()->assertJsonPath('error.code', 'unsupported_content');
});

test('Office serializes a typed current verification error when the sum overflows after commit', function (): void {
    $fixture = new SheetCommandFixture($this->app, workbook: additionBudget());
    $fixture->authorizeHttp();
    $read = $fixture->call(OfficeOperation::Read, ['selector' => additionSelector()]);
    $prepare = $fixture->call(OfficeOperation::Prepare, prepareAdditionInput($read->result->read_token));
    $commit = $fixture->call(OfficeOperation::Commit, [
        'command_id' => 'add-later-sum-overflow', 'proposal_id' => $prepare->result->proposal_id, 'digest' => $prepare->result->digest,
    ]);
    expect($commit->ok)->toBeTrue();

    foreach ([2 => [400, 50], 3 => [350, 40]] as $row => [$rent, $utilities]) {
        expect($fixture->humanSetNumber('budget', $row, 3, (object) ['number' => $rent], 1e308)['state'])->toBe('committed')
            ->and($fixture->humanSetNumber('budget', $row, 4, (object) ['number' => $utilities], 0)['state'])->toBe('committed');
    }

    $input = ['resource_id' => $fixture->node->id, 'receipt_id' => $commit->result->receipt_id];
    $verify = fn (string $mode) => $this->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1, 'operation' => OfficeOperation::Verify->value, 'input' => $input + ['mode' => $mode],
    ], ['Authorization' => 'Bearer scenario-test-token']);
    $verify('current')->assertUnprocessable()->assertExactJson([
        'version' => 1, 'operation' => OfficeOperation::Verify->value, 'ok' => false,
        'error' => ['code' => 'unsupported_content', 'retryable' => false, 'next_action' => 'stop'],
    ]);
    $verify('at_commit')->assertOk()->assertJsonPath('result.outcome', 'passed')->assertJsonPath('result.checks.4.actual', 840);
});

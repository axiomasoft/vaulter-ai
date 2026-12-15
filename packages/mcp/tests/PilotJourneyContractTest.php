<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Workspace\ExternalDraftRun;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Mcp\Http\McpHeaders;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;
use Vaulter\Ai\Sheets\Host\DriveWorkbookOperations;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TestOwner;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Sheets\Data\WorkbookCommand;

uses(OfficeTestCase::class);

function pilotMcpPost(
    OfficeTestCase $test,
    string $rawBody,
    array $headers = [],
    string $token = 'tok-a',
): TestResponse {
    $defaultHeaders = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json, text/event-stream',
        'Content-Type' => 'application/json',
        'MCP-Protocol-Version' => McpHeaders::PROTOCOL_VERSION,
        'Origin' => 'https://app.example.test',
    ];
    foreach ($headers as $k => $v) {
        $defaultHeaders[$k] = $v;
    }

    $server = [];
    foreach ($defaultHeaders as $k => $v) {
        $key = 'HTTP_'.strtoupper(str_replace('-', '_', $k));
        if ($key === 'HTTP_CONTENT_TYPE') {
            $server['CONTENT_TYPE'] = $v;
        } else {
            $server[$key] = $v;
        }
    }

    return $test->call('POST', '/mcp/office', [], [], [], $server, $rawBody);
}

function pilotMcpCall(
    OfficeTestCase $test,
    string $toolName,
    array $arguments,
    string $token = 'tok-a',
    array $extraMeta = [],
): TestResponse {
    $meta = array_merge([
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new \stdClass,
    ], $extraMeta);

    $body = json_encode([
        'jsonrpc' => '2.0',
        'id' => 'pilot-'.$toolName,
        'method' => 'tools/call',
        'params' => [
            'name' => $toolName,
            'arguments' => $arguments === [] ? new \stdClass : $arguments,
            '_meta' => $meta,
        ],
    ], JSON_THROW_ON_ERROR);

    return pilotMcpPost($test, $body, [
        'Mcp-Method' => 'tools/call',
        'Mcp-Name' => $toolName,
    ], $token);
}

test('P6.1-P6.2 pilot scope, T01-T10 dual-resource journey on MCP, and switch behavior pass cleanly', function (): void {
    $fix = new McpTestFixture($this->app);
    $docId = $fix->office->node->id;

    // T01: Create workbook on same drive (A1) + foreign workspace (B1)
    Config::set('vaulter-ai-sheets.default_tenant_id', '61');
    Config::set('vaulter-ai.profiles.sheets', [
        'executor' => 'agentools',
        'commands' => ['sheet.fill_formula@1'],
        'approval' => 'human',
        'revision' => 'rev-pilot-1',
    ]);
    $payloadMethod = new \ReflectionMethod(SheetCommandFixture::class, 'buildWorkbookPayload');
    $bookNode = Documents::in($fix->office->drive->actingAs($fix->office->actor))
        ->create('Бюджет', 'vaulter/spreadsheet', $payloadMethod->invoke(null, null, []));

    // Grant A & B WRITER on bookNode's drive, and C READER on both doc and book
    $fix->office->drive->access()->grant($docId, new GrantInput(Subject::ofModel($fix->office->actor), RoleRegistry::WRITER));
    $fix->office->drive->access()->grant($bookNode->id, new GrantInput(Subject::ofModel($fix->office->actor), RoleRegistry::WRITER));

    $reviewer = TestActor::query()->create(['name' => 'Reviewer B', 'email' => 'pilot-b@example.test']);
    $fix->office->drive->access()->grant($docId, new GrantInput(Subject::ofModel($reviewer), RoleRegistry::WRITER));
    $fix->office->drive->access()->grant($bookNode->id, new GrantInput(Subject::ofModel($reviewer), RoleRegistry::WRITER));
    $ctxB = new CallContext('61', 'default', 'user/'.$reviewer->getKey(), driveId: $fix->office->drive->snapshot()->id, actor: $reviewer);

    $reader = TestActor::query()->create(['name' => 'Reader C', 'email' => 'pilot-c@example.test']);
    $fix->office->drive->access()->grant($docId, new GrantInput(Subject::ofModel($reader), RoleRegistry::READER));
    $bookReaderGrant = $fix->office->drive->access()->grant($bookNode->id, new GrantInput(Subject::ofModel($reader), RoleRegistry::READER));
    $ctxC = new CallContext('61', 'default', 'user/'.$reader->getKey(), driveId: $fix->office->drive->snapshot()->id, actor: $reader);
    $fix->registerPrincipal('tok-pilot-c', 'grant-pilot-c', $ctxC, ['office.read'], 'user-pilot-c');

    // Foreign tenant/workspace B1 must be invisible to A
    $foreignOwner = TestOwner::query()->create(['name' => 'Foreign Workspace B1']);
    $foreignDrive = Vaulter::drive($foreignOwner)->asSystem('seed-foreign');
    $foreignDoc = Documents::in($foreignDrive)->create('Foreign Secret B1', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'p1'], 'content' => [['type' => 'text', 'text' => 'Secret']]]],
    ]);

    Config::set('vaulter-ai.profiles.documents', [
        'executor' => 'agentools',
        'commands' => ['text.replace_exact@1', 'sheet.fill_formula@1'],
        'approval' => 'human',
        'revision' => 'rev-pilot-1',
    ]);
    Config::set('vaulter-ai.profiles.default', [
        'executor' => 'agentools',
        'commands' => ['text.replace_exact@1', 'sheet.fill_formula@1'],
        'approval' => 'human',
        'revision' => 'rev-pilot-1',
    ]);

    // T01: Search under A sees A1 resources, never foreignDoc; C sees read tools only
    $searchRes = pilotMcpCall($this, 'office_search', ['query' => 'Foreign'])->assertOk();
    expect($searchRes->json('result.structuredContent.result.items'))->toBe([]);
    expect(pilotMcpCall($this, 'office_read', [
        'resource_id' => $foreignDoc->id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p1'],
    ])->json('result.structuredContent.error.code'))->toBe('resource_unavailable');

    /** @var ExternalDraftRun $externalRuns */
    $externalRuns = $this->app->make(ExternalDraftRun::class);
    $reserved = $externalRuns->reserve($fix->office->context, 'pilot-mcp-evt-1', [
        ['resource_id' => $docId, 'command' => 'text.replace_exact@1'],
        ['resource_id' => $bookNode->id, 'command' => 'sheet.fill_formula@1'],
    ]);
    $runId = $reserved['run_id'];
    $docStepId = (int) collect($reserved['steps'])->firstWhere('resource_id', $docId)['step_id'];
    $bookStepId = (int) collect($reserved['steps'])->firstWhere('resource_id', $bookNode->id)['step_id'];

    // T02: Read p42 & sheet_table
    $docRead = pilotMcpCall($this, 'office_read', [
        'resource_id' => $docId,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])->assertOk();
    $docToken = (string) $docRead->json('result.structuredContent.result.read_token');

    $bookRead = pilotMcpCall($this, 'office_read', [
        'resource_id' => $bookNode->id,
        'selector' => [
            'kind' => 'sheet_table',
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'columns' => ['actual', 'plan'],
            'row_ids' => ['r-telecom', 'r-travel'],
        ],
    ])->assertOk();
    expect($this->app->make(OfficeRegistry::class)->command('sheet.fill_formula@1'))->not->toBeNull();
    expect($bookRead->json('result.isError'))->toBeFalse(json_encode($bookRead->json()));
    $bookToken = (string) $bookRead->json('result.structuredContent.result.read_token');

    // T03: Bound prepare Pdoc & Pbook + replay on Pdoc keeps proposal count = 2
    $prepDoc = pilotMcpCall($this, 'office_prepare', [
        'resource_id' => $docId,
        'command' => 'text.replace_exact@1',
        'read_token' => $docToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], extraMeta: ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $docStepId]])->assertOk();
    $pDocId = (string) $prepDoc->json('result.structuredContent.result.proposal_id');
    $pDocDigest = (string) $prepDoc->json('result.structuredContent.result.digest');

    $prepDocReplay = pilotMcpCall($this, 'office_prepare', [
        'resource_id' => $docId,
        'command' => 'text.replace_exact@1',
        'read_token' => $docToken,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], extraMeta: ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $docStepId]])->assertOk();
    expect($prepDocReplay->json('result.structuredContent.result.proposal_id'))->toBe($pDocId);

    $prepBook = pilotMcpCall($this, 'office_prepare', [
        'resource_id' => $bookNode->id,
        'command' => 'sheet.fill_formula@1',
        'read_token' => $bookToken,
        'arguments' => [
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'scope' => 'fixed_members',
            'destination_column_id' => 'delta',
            'expression' => [
                'op' => 'subtract',
                'left_column_id' => 'actual',
                'right_column_id' => 'plan',
            ],
        ],
    ], extraMeta: ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $bookStepId]])->assertOk();
    expect($prepBook->json('result.isError'))->toBeFalse(json_encode($prepBook->json()));
    $pBookId = (string) $prepBook->json('result.structuredContent.result.proposal_id');
    $pBookDigest = (string) $prepBook->json('result.structuredContent.result.digest');

    expect(DB::table('v_ai_proposals')->whereIn('resource_id', [$docId, $bookNode->id])->count())->toBe(2);

    // T04: Neighbor edit on p71 before B approves Pdoc -> Rdoc + verify(at_commit) passes
    $fix->office->edit('p71', static fn (): array => [['type' => 'text', 'text' => 'Account B terms.']]);
    /** @var OfficeWorkspaceService $ws */
    $ws = $this->app->make(OfficeWorkspaceService::class);
    $ws->decideProposal($ctxB, $pDocId, $pDocDigest, true);

    $docStatus = pilotMcpCall($this, 'workspace_proposal_status', ['proposal_id' => $pDocId])->assertOk();
    $rDoc = (string) $docStatus->json('result.structuredContent.result.receipt_id');
    expect($rDoc)->not->toBeEmpty()
        ->and(DB::table('v_ai_text_commands')->where('resource_id', $docId)->count())->toBe(1);

    $verifyDoc = pilotMcpCall($this, 'office_verify', [
        'resource_id' => $docId,
        'mode' => 'at_commit',
        'receipt_id' => $rDoc,
    ])->assertOk();
    expect($verifyDoc->json('result.structuredContent.result.outcome'))->toBe('passed');

    // T05: Manual cell conflict before B approves Pbook -> precondition_failed, 0 book effects
    $ops = $fix->office->drive->actingAs($fix->office->actor)->extension(DriveWorkbookOperations::class);
    $catalog = $ops->catalog($bookNode->id);
    $costsTable = collect($catalog['workbook']->tables)->firstWhere('table_id', 'costs');
    $cols = array_column($costsTable->columns, 'column', 'column_id');
    $deltaCol = $cols['delta'];
    $firstRow = $costsTable->rows[0]->row;
    $ops->commit($bookNode->id, new WorkbookCommand(
        id: 'human-conflict-'.Str::uuid7(),
        policy: 'exact_base',
        generation: $catalog['marker']->generation,
        ifMatch: $catalog['etag'],
        commands: [
            (object) [
                'kind' => 'set_values',
                'sheet_id' => 'expenses',
                'row' => $firstRow,
                'column' => $deltaCol,
                'expected' => [[null]],
                'values' => [[(object) ['number' => 17]]],
            ],
        ],
    ));
    $failed = null;
    try {
        $ws->decideProposal($ctxB, $pBookId, $pBookDigest, true);
    } catch (OfficeException $e) {
        $failed = $e;
    }
    expect($failed?->errorCode)->toBe(ErrorCode::PreconditionFailed);
    $ws->decideProposal($ctxB, $pBookId, $pBookDigest, false);

    $bookStatus1 = pilotMcpCall($this, 'workspace_proposal_status', ['proposal_id' => $pBookId])->assertOk();
    expect($bookStatus1->json('result.structuredContent.result.human_status'))->toBe('rejected')
        ->and(DB::table('v_ai_owner_routes')->where('resource_id', $bookNode->id)->whereNotNull('receipt_id')->count())->toBe(0);

    // T06: Run state is partially_applied
    $runView = $ws->showRun($fix->office->context, $runId);
    expect($runView['state'])->toBe('partially_applied');

    // T07: Retry only book target -> Pbook2 + new digest, 0 writes before B approval
    $retriedBook = $externalRuns->retryTarget($fix->office->context, $runId, $bookStepId);
    $bookStep2Id = $retriedBook['steps'][0]['step_id'];
    $bookRead2 = pilotMcpCall($this, 'office_read', [
        'resource_id' => $bookNode->id,
        'selector' => [
            'kind' => 'sheet_table',
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'columns' => ['actual', 'plan'],
            'row_ids' => ['r-telecom', 'r-travel'],
        ],
    ])->assertOk();
    $bookToken2 = (string) $bookRead2->json('result.structuredContent.result.read_token');
    $prepBook2 = pilotMcpCall($this, 'office_prepare', [
        'resource_id' => $bookNode->id,
        'command' => 'sheet.fill_formula@1',
        'read_token' => $bookToken2,
        'arguments' => [
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'scope' => 'fixed_members',
            'destination_column_id' => 'delta',
            'expression' => [
                'op' => 'subtract',
                'left_column_id' => 'actual',
                'right_column_id' => 'plan',
            ],
        ],
    ], extraMeta: ['com.axiomasoft/officeRun' => ['run_id' => $runId, 'step_id' => $bookStep2Id]])->assertOk();
    $pBook2Id = (string) $prepBook2->json('result.structuredContent.result.proposal_id');
    $pBook2Digest = (string) $prepBook2->json('result.structuredContent.result.digest');
    expect(DB::table('v_ai_owner_routes')->where('resource_id', $bookNode->id)->whereNotNull('receipt_id')->count())->toBe(0);

    // T08-T09: B approves Pbook2 -> Rbook2 + verify(at_commit) -> run completed
    $ws->decideProposal($ctxB, $pBook2Id, $pBook2Digest, true);
    $bookStatus2 = pilotMcpCall($this, 'workspace_proposal_status', ['proposal_id' => $pBook2Id])->assertOk();
    $rBook2 = (string) $bookStatus2->json('result.structuredContent.result.receipt_id');
    expect($rBook2)->not->toBeEmpty()
        ->and(DB::table('v_ai_owner_routes')->where('resource_id', $bookNode->id)->whereNotNull('receipt_id')->count())->toBe(1);

    $verifyBook = pilotMcpCall($this, 'office_verify', [
        'resource_id' => $bookNode->id,
        'mode' => 'at_commit',
        'receipt_id' => $rBook2,
    ])->assertOk();
    expect($verifyBook->json('result.structuredContent.result.outcome'))->toBe('passed');

    $finalRun = $ws->showRun($fix->office->context, $runId);
    expect($finalRun['state'])->toBe('completed');

    // T10: Revoke C's view on workbook -> C still reads doc, denied on workbook
    $fix->office->drive->access()->revoke($bookNode->id, $bookReaderGrant->id);
    expect(pilotMcpCall($this, 'office_read', [
        'resource_id' => $docId,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ], token: 'tok-pilot-c')->json('result.isError'))->toBeFalse();
    expect(pilotMcpCall($this, 'office_read', [
        'resource_id' => $bookNode->id,
        'selector' => [
            'kind' => 'sheet_table',
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'columns' => ['actual', 'plan'],
            'row_ids' => ['r-telecom', 'r-travel'],
        ],
    ], token: 'tok-pilot-c')->json('result.structuredContent.error.code'))->toBe('resource_unavailable');

    // PilotSwitch: switching profile to read-only blocks new prepare while read still works
    Config::set('vaulter-ai.profiles.default.commands', []);
    Config::set('vaulter-ai.profiles.default.revision', 'rev-pilot-2');
    $listAfterSwitch = pilotMcpPost($this, json_encode([
        'jsonrpc' => '2.0',
        'id' => 'switch-1',
        'method' => 'tools/list',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass]],
    ], JSON_THROW_ON_ERROR), ['Mcp-Method' => 'tools/list'])->assertOk();
    expect(count($listAfterSwitch->json('result.tools')))->toBe(7);
    expect(pilotMcpCall($this, 'office_read', [
        'resource_id' => $docId,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ])->json('result.isError'))->toBeFalse();
});

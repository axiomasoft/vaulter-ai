<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Vaulter\Ai\Bench\OfficeCostCompare;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

require_once dirname(__DIR__, 3).'/bench/office/compare.php';

test('a truncated, over-budget, or limit_exceeded read is not admissible model context', function (): void {
    $limits = [
        'search_page_max' => 5,
        'read_max_rows' => 20,
        'read_max_bytes' => 16384,
        'prepare_max_targets' => 20,
    ];

    $truncated = OfficeCostCompare::admit([
        'ok' => true,
        'error_code' => null,
        'truncated' => true,
        'complete' => false,
        'bytes' => 400,
        'rows' => 20,
    ], $limits);
    expect($truncated['admissible'])->toBeFalse()
        ->and($truncated['must_narrow'])->toBeTrue()
        ->and($truncated['fatal'])->toBeFalse()
        ->and($truncated['reasons'])->toContain('incomplete_page');

    $overBytes = OfficeCostCompare::admit([
        'ok' => true,
        'error_code' => null,
        'truncated' => false,
        'complete' => true,
        'bytes' => 16385,
        'rows' => 2,
    ], $limits);
    expect($overBytes['admissible'])->toBeFalse()
        ->and($overBytes['must_narrow'])->toBeTrue()
        ->and($overBytes['reasons'])->toContain('over_bytes');

    $limit = OfficeCostCompare::admit([
        'ok' => false,
        'error_code' => 'limit_exceeded',
        'truncated' => false,
        'complete' => false,
        'bytes' => 80,
        'rows' => 0,
    ], $limits);
    expect($limit['admissible'])->toBeFalse()
        ->and($limit['must_narrow'])->toBeTrue()
        ->and($limit['fatal'])->toBeFalse();

    $admitted = OfficeCostCompare::admit([
        'ok' => true,
        'error_code' => null,
        'truncated' => false,
        'complete' => true,
        'bytes' => 500,
        'rows' => 2,
    ], $limits);
    expect($admitted['admissible'])->toBeTrue()
        ->and($admitted['must_narrow'])->toBeFalse()
        ->and($admitted['fatal'])->toBeFalse();
});

test('office cost bench records both branches on the 1x and 10x assignment corpora', function (): void {
    $workload = json_decode(
        (string) file_get_contents(dirname(__DIR__, 3).'/bench/office/workload.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $workload['iterations'] = ['warmup' => 0, 'measured' => 2];

    $report = OfficeCostCompare::run($this->app, $workload);

    expect($report['comparison_valid'])->toBeTrue($report['invalid_reason'] ?? '')
        ->and($report['schema'])->toBe('vaulter-ai-office-bench-report/v1')
        ->and($report['identity']['profile']['matches_declaration'])->toBeTrue()
        ->and($report['identity']['profile']['limits'])->toMatchArray([
            'search_page_max' => 5,
            'read_max_rows' => 20,
            'read_max_bytes' => 16384,
            'prepare_max_targets' => 20,
        ])
        ->and($report['identity']['git'])->toHaveKeys(['sha', 'dirty'])
        ->and($report['identity']['lock']['path'])->toBe('composer.lock')
        ->and($report['identity']['build']['univer'])->toBe('1.5.2')
        ->and($report['identity']['model']['mode'])->toBe('fake')
        ->and($report['identity']['engine']['buffers']['status'])->toBeIn(['measured', 'unmeasured']);

    expect($report['scales'])->toHaveCount(2)
        ->and(array_column($report['profiles']['search']['scales'], 'visible_documents'))->toBe([10, 100])
        ->and(array_column($report['profiles']['search']['scales'], 'page_size'))->toBe([5, 5]);
    foreach ($report['scales'] as $scale) {
        expect($scale['branches'])->toHaveKeys(['full_snapshot', 'sdk_selection']);
        $full = $scale['branches']['full_snapshot'];
        $sdk = $scale['branches']['sdk_selection'];

        foreach ([$full, $sdk] as $branch) {
            expect($branch['correct'])->toBeTrue(implode('; ', $branch['correctness_errors']))
                ->and($branch['observed_truth']['clause'])->toBe('Оплата в течение 30 дней.')
                ->and($branch['observed_truth']['verify_at_commit'])->toBe('passed')
                ->and($branch['observed_truth']['verify_current'])->toBe('passed')
                ->and($branch['observed_truth']['rows']['r-telecom']['value'])->toEqual(20)
                ->and($branch['observed_truth']['rows']['r-telecom']['formula'])->toBe('=C2-B2')
                ->and($branch['observed_truth']['rows']['r-travel']['value'])->toEqual(-20)
                ->and($branch['observed_truth']['rows']['r-travel']['formula'])->toBe('=C3-B3')
                ->and($branch['observed_truth']['rows']['r-fees']['value'])->toEqual(77)
                ->and($branch['observed_truth']['rows']['r-fees']['formula'])->toBeNull()
                ->and($branch['tokens']['provider_input']['status'])->toBe('unmeasured')
                ->and($branch['tokens']['provider_output']['status'])->toBe('unmeasured')
                ->and($branch['tokens']['tokenizer_estimate_input']['status'])->toBe('unmeasured')
                ->and($branch['tokens']['tokenizer_estimate_output']['status'])->toBe('unmeasured')
                ->and($branch['model_calls']['provider'])->toBe(0)
                ->and($branch['phases']['cold_read']['temperature'])->toBe('cold')
                ->and($branch['phases']['warm_read']['temperature'])->toBe('warm')
                ->and($branch['phases']['warm_read']['sample_count'])->toBe(2)
                ->and($branch['phases']['warm_read']['p95_confidence'])->toBe('indicative')
                ->and($branch['phases']['cold_read']['sql_queries'])->toBeGreaterThan(0)
                ->and($branch['phases']['write']['http_requests'])->toBeGreaterThan(0)
                ->and($branch['phases']['rebuild']['documents_reindexed'])->toBeGreaterThan(0);
        }

        expect($sdk['local_sdk']['prepare']['sql_queries'])->toBeGreaterThan(0)
            ->and($sdk['local_sdk']['verify_at_commit']['ms'])->toBeGreaterThanOrEqual(0)
            ->and($sdk['local_sdk']['verify_current']['response_bytes'])->toBeGreaterThan(0)
            ->and($sdk['provider_latency']['status'])->toBe('unmeasured')
            ->and($sdk['phases']['warm_read']['read_timing_samples'][0])
            ->toHaveKeys(['authorization', 'table_selector', 'table_cells', 'table_values', 'read_token', 'serialization'])
            ->and($sdk['model_context_limited_to_selection'])->toBeTrue()
            ->and($sdk['model_context_contains']['filler_block'])->toBeFalse()
            ->and($sdk['model_context_contains']['filler_row'])->toBeFalse()
            ->and($sdk['model_context_contains']['untouched_row'])->toBeFalse()
            ->and($sdk['model_context_contains']['target_row'])->toBeTrue()
            ->and($sdk['model_context_contains']['clause'])->toBeTrue()
            ->and($sdk['snapshot_utf8_bytes'])->toBe(0);

        $optimization = $scale['optimization'];
        expect($optimization['reduced'])->toBeBool();
        if ($optimization['reduced'] !== true) {
            expect($optimization['section'])->toBeString()->not->toBe('')
                ->and($optimization['working_configuration']['scale'])->toBe($scale['id'])
                ->and($optimization['working_configuration']['engine']['db_driver'])->toBeString();
        }
    }

    $wide = $report['scales'][1];
    expect($wide['id'])->toBe('10x')
        ->and($wide['branches']['full_snapshot']['narrowed'])->toBeTrue()
        ->and($wide['branches']['full_snapshot']['narrow_reasons'])->not->toBeEmpty()
        ->and($wide['branches']['full_snapshot']['snapshot_utf8_bytes'])->toBeGreaterThan(16384)
        ->and($wide['branches']['full_snapshot']['model_context_contains']['filler_block'])->toBeFalse()
        ->and($wide['branches']['full_snapshot']['model_context_limited_to_selection'])->toBeTrue();

    expect($report['profiles']['chat']['correct'])->toBeTrue(implode('; ', $report['profiles']['chat']['errors'] ?? []))
        ->and($report['profiles']['chat']['sse_delta_frames'])->toBeGreaterThanOrEqual(1)
        ->and($report['profiles']['chat']['sse_deltas_during_turn'])->toBeGreaterThanOrEqual(1);
});

test('chat SSE bench rejects runs whose deltas all arrive after ChatTurn finishes', function (): void {
    $postTurnOnly = [
        'connected' => true,
        'frames' => 11,
        'delta_frames' => 10,
        'deltas_during_turn' => 0,
        'first_delta_ns' => 2_000_000,
        'received_text' => 'hello',
        'done' => true,
    ];
    expect(OfficeCostCompare::validateChatStream($postTurnOnly, 'hello', 1_500_000))
        ->toContain('SSE consumer did not receive any assistant.delta frame while ChatTurn was active');

    $activeTurn = [
        ...$postTurnOnly,
        'deltas_during_turn' => 3,
        'first_delta_ns' => 1_000_000,
    ];
    expect(OfficeCostCompare::validateChatStream($activeTurn, 'hello', 1_500_000))->toBe([]);
});

test('failed benchmark boot cleans up its temporary PostgreSQL schema', function (): void {
    $root = dirname(__DIR__, 3);
    $driver = DB::connection()->getDriverName();
    $before = $driver === 'pgsql'
        ? array_map(
            static fn (object $row): string => (string) $row->schema_name,
            DB::select("SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'vaulter_ai_bench_%'"),
        )
        : [];

    $conn = $this->app['config']->get('database.connections.testing', []);
    $env = [
        'VAULTER_TEST_ID_STRATEGY' => 'h08_invalid',
        'APP_ENV' => 'testing',
        'APP_KEY' => 'base64:tJ4mVwShl8LETWdRtTCwcoKS7MS2ipekchk9seHrIVc=',
        'DB_CONNECTION' => $driver,
    ];
    if ($driver === 'pgsql' && is_array($conn)) {
        $env += [
            'DB_HOST' => (string) ($conn['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($conn['port'] ?? '5432'),
            'DB_DATABASE' => (string) ($conn['database'] ?? 'vaulter_ai_test'),
            'DB_USERNAME' => (string) ($conn['username'] ?? 'vaulter'),
            'DB_PASSWORD' => (string) ($conn['password'] ?? 'vaulter'),
        ];
    } else {
        $env['DB_DATABASE'] = ':memory:';
    }

    $process = new Process(
        ['php', 'bench/office/compare.php', '--warmup=0', '--measured=1'],
        $root,
        $env,
        timeout: 30,
    );
    $process->run();

    expect($process->getExitCode())->not->toBe(0);

    if ($driver === 'pgsql') {
        $after = array_map(
            static fn (object $row): string => (string) $row->schema_name,
            DB::select("SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'vaulter_ai_bench_%'"),
        );
        expect($after)->toBe($before);
    }
});

test('neither page of a 30-row request authorizes an entire selection under a 20-row cap', function (): void {
    config(['vaulter-ai.limits.read_default_limit' => 30, 'vaulter-ai.limits.read_max_rows' => 20]);
    $rows = array_map(static fn (int $i): array => [
        'row_id' => 'r-'.$i, 'plan' => 10, 'actual' => 12, 'delta' => null,
    ], range(1, 30));
    $fixture = new SheetCommandFixture($this->app, seed: [
        'sheet_id' => 'expenses', 'table_id' => 'costs', 'first_data_row' => 2, 'rows' => $rows,
    ]);
    $selector = [
        'kind' => 'sheet_table', 'sheet_id' => 'expenses', 'table_id' => 'costs',
        'columns' => ['plan', 'actual'], 'row_ids' => array_column($rows, 'row_id'),
    ];
    $prepare = fn (string $token) => $fixture->call(OfficeOperation::Prepare, [
        'read_token' => $token, 'command' => 'sheet.fill_formula@1',
        'arguments' => (object) [
            'sheet_id' => 'expenses', 'table_id' => 'costs', 'scope' => 'fixed_members',
            'destination_column_id' => 'delta',
            'expression' => (object) ['op' => 'subtract', 'left_column_id' => 'actual', 'right_column_id' => 'plan'],
        ],
    ]);
    $first = $fixture->call(OfficeOperation::Read, ['selector' => (object) $selector])->result;
    expect($first->truncated)->toBeTrue()->and($first->data->rows)->toHaveCount(20)
        ->and($prepare($first->read_token)->errorCode)->toBe(ErrorCode::PreconditionFailed);
    $last = $fixture->call(OfficeOperation::Read, ['selector' => (object) $selector, 'cursor' => $first->next_cursor])->result;
    expect($last->truncated)->toBeFalse()->and($last->data->rows)->toHaveCount(10)
        ->and($prepare($last->read_token)->errorCode)->toBe(ErrorCode::PreconditionFailed);
    $selector['row_ids'] = ['r-30', 'r-1'];
    $exact = $fixture->call(OfficeOperation::Read, ['selector' => (object) $selector])->result;
    expect(array_column($exact->data->rows, 'row_id'))->toBe(['r-1', 'r-30'])
        ->and($prepare($exact->read_token)->ok)->toBeTrue();
});

test('missing tokenizer observations cannot turn into zero cost', function (): void {
    $record = ['tokenizer_estimate_input' => ['tokens' => 15], 'tokenizer_estimate_output' => ['tokens' => 2]];
    expect(OfficeCostCompare::tokenTotals([$record])['total_tokens'])->toBe(17)
        ->and(OfficeCostCompare::tokenTotals([$record, []])['total_tokens'])->toBeNull();
});

test('failed, incomplete, or inaccurate warm reads invalidate the comparison', function (): void {
    $assignment = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/bench/office/workload.json'), true, 512, JSON_THROW_ON_ERROR)['assignment'];
    $selection = [
        'clause' => ['admission' => ['admissible' => true], 'result' => ['data' => [
            'kind' => 'text_block', 'block_id' => 'p-payment', 'segments' => [['text' => $assignment['clause_text']]],
        ]]],
        'sheet' => ['admission' => ['admissible' => true], 'result' => ['data' => [
            'kind' => 'sheet_table', 'sheet_id' => 'expenses', 'table_id' => 'costs',
            'rows' => [
                ['row_id' => 'r-telecom', 'values' => ['plan' => 100, 'actual' => 120]],
                ['row_id' => 'r-travel', 'values' => ['plan' => 200, 'actual' => 180]],
            ],
        ]]],
    ];
    expect(OfficeCostCompare::matchesSelection($selection, $assignment))->toBeTrue();
    foreach (['clause.admission.admissible', 'sheet.result.data.rows.1.row_id', 'sheet.result.data.rows.0.values.plan', 'sheet.result'] as $field) {
        $invalid = $selection;
        data_set($invalid, $field, null);
        expect(OfficeCostCompare::matchesSelection($invalid, $assignment))->toBeFalse();
    }
});

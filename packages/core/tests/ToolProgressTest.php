<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Protocol\ModelToolArguments;
use Vaulter\Ai\Core\Workspace\ToolProgress;

it('hints on second identical read and stops with repeated_read on third', function (): void {
    $progress = new ToolProgress;
    $read = [
        'role' => 'tool',
        'name' => OfficeOperation::Read->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'selector' => ['kind' => 'range', 'from' => 0, 'to' => 10]],
        'response' => ['ok' => true, 'result' => ['marker' => 'rev-1', 'text' => 'hello']],
    ];

    expect($progress->recordMessage($read))->toMatchArray(['status' => 'ok', 'count' => 1]);
    expect($progress->recordMessage($read))->toMatchArray([
        'status' => 'hint',
        'diagnostic' => ToolProgress::DIAGNOSTIC_REPEATED_READ,
        'count' => 2,
    ]);
    expect($progress->recordMessage($read))->toMatchArray([
        'status' => 'stop',
        'diagnostic' => ToolProgress::DIAGNOSTIC_REPEATED_READ,
        'count' => 3,
    ]);
});

it('resets repeated read counter when marker changes', function (): void {
    $progress = new ToolProgress;
    $readV1 = [
        'role' => 'tool',
        'name' => OfficeOperation::Read->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'selector' => ['kind' => 'range', 'from' => 0, 'to' => 10]],
        'response' => ['ok' => true, 'result' => ['marker' => 'rev-1', 'text' => 'hello']],
    ];
    $readV2 = [
        'role' => 'tool',
        'name' => OfficeOperation::Read->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'selector' => ['kind' => 'range', 'from' => 0, 'to' => 10]],
        'response' => ['ok' => true, 'result' => ['marker' => 'rev-2', 'text' => 'hello']],
    ];

    expect($progress->recordMessage($readV1)['status'])->toBe('ok');
    expect($progress->recordMessage($readV1)['status'])->toBe('hint');
    expect($progress->recordMessage($readV2))->toMatchArray(['status' => 'ok', 'count' => 1]);
});

it('does not treat adjacent pages with different cursors as repeated reads', function (): void {
    $progress = new ToolProgress;
    $page1 = [
        'role' => 'tool',
        'name' => OfficeOperation::Read->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'selector' => ['kind' => 'list', 'cursor' => 'c1']],
        'response' => ['ok' => true, 'result' => ['marker' => 'rev-1', 'items' => []]],
    ];
    $page2 = [
        'role' => 'tool',
        'name' => OfficeOperation::Read->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'selector' => ['kind' => 'list', 'cursor' => 'c2']],
        'response' => ['ok' => true, 'result' => ['marker' => 'rev-1', 'items' => []]],
    ];
    $page3 = [
        'role' => 'tool',
        'name' => OfficeOperation::Read->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'selector' => ['kind' => 'list', 'cursor' => 'c3']],
        'response' => ['ok' => true, 'result' => ['marker' => 'rev-1', 'items' => []]],
    ];

    expect($progress->recordMessage($page1)['status'])->toBe('ok');
    expect($progress->recordMessage($page2)['status'])->toBe('ok');
    expect($progress->recordMessage($page3)['status'])->toBe('ok');
});

it('rebuilds repeated read counters from persisted messages after worker restart', function (): void {
    $read = [
        'role' => 'tool',
        'name' => OfficeOperation::Read->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'selector' => ['kind' => 'doc']],
        'response' => ['ok' => true, 'result' => ['marker' => 'rev-1', 'text' => 'abc']],
    ];

    $restored = new ToolProgress;
    $restored->rebuildFromMessages([$read, $read]);

    expect($restored->recordMessage($read))->toMatchArray([
        'status' => 'stop',
        'diagnostic' => ToolProgress::DIAGNOSTIC_REPEATED_READ,
        'count' => 3,
    ]);
});

it('stops after three consecutive identical validation errors', function (): void {
    $progress = new ToolProgress;
    $err = [
        'role' => 'tool',
        'name' => OfficeOperation::Prepare->toolName(),
        'arguments' => ['resource_id' => 'doc-1', 'command' => 'bad'],
        'response' => ['ok' => false, 'error_code' => 'invalid_input', 'safe_error' => 'invalid_input'],
    ];

    expect($progress->recordMessage($err)['status'])->toBe('ok');
    expect($progress->recordMessage($err)['status'])->toBe('ok');
    expect($progress->recordMessage($err))->toMatchArray([
        'status' => 'stop',
        'diagnostic' => ToolProgress::DIAGNOSTIC_REPEATED_VALIDATION_ERROR,
        'count' => 3,
    ]);
});

it('enforces 65536 byte limit on ModelToolArguments before decoding in native and json-string modes', function (): void {
    $exact = '{"k":"'.str_repeat('a', ModelToolArguments::MAX_BYTES - 8).'"}';
    expect(strlen($exact))->toBe(ModelToolArguments::MAX_BYTES);
    expect(ModelToolArguments::decode(OfficeOperation::Read, 'native', $exact))->toBe($exact);

    $over = $exact.' ';
    expect(strlen($over))->toBe(ModelToolArguments::MAX_BYTES + 1);

    foreach (['native', 'json-string'] as $mode) {
        $thrown = null;
        try {
            ModelToolArguments::decode(OfficeOperation::Read, $mode, $over);
        } catch (OfficeException $e) {
            $thrown = $e;
        }
        expect($thrown)->toBeInstanceOf(OfficeException::class);
        expect($thrown->errorCode)->toBe(ErrorCode::LimitExceeded);
    }
});

it('verifies redaction marker counts strictly', function (): void {
    $orig = 'Keep [[REDACTED_1]] and [[REDACTED_1]] intact.';
    expect(ContentProtectionPolicy::verifyRedactionMarkers($orig, 'Updated [[REDACTED_1]] plus [[REDACTED_1]].'))->toBeTrue();
    expect(ContentProtectionPolicy::verifyRedactionMarkers($orig, 'Updated [[REDACTED_1]] only.'))->toBeFalse();
    expect(ContentProtectionPolicy::verifyRedactionMarkers($orig, 'Updated [[REDACTED_1]] [[REDACTED_1]] [[REDACTED_2]].'))->toBeFalse();
});

it('prunes old editor snapshots while keeping the latest and preserving tool messages', function (): void {
    $messages = [
        ['role' => 'user', 'content' => 'turn 1', 'selection' => ['from' => 0, 'to' => 5]],
        ['role' => 'tool', 'name' => 'office_prepare', 'call_id' => 'c1', 'response' => ['proposal_id' => 'p1']],
        ['role' => 'user', 'content' => 'turn 2', 'selection' => ['from' => 10, 'to' => 15]],
    ];

    $pruned = ToolProgress::pruneSnapshots($messages, keepLatest: 1);

    expect($pruned[0])->not->toHaveKey('selection');
    expect($pruned[1]['response']['proposal_id'])->toBe('p1');
    expect($pruned[2]['selection'])->toBe(['from' => 10, 'to' => 15]);
});

<?php

declare(strict_types=1);

use AgenTools\Error\ToolExecutionResult;
use Illuminate\Support\Facades\Config;
use Vaulter\Ai\AgenTools\OfficeToolDescriptorRegistry;
use Vaulter\Ai\AgenTools\OfficeToolPort;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Tests\Support\AgenToolsTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(AgenToolsTestCase::class);

/*
 * The permission gates an agent hits through the tool port before anything reaches the office:
 * the profile's published commands, the installed command versions, the command's required
 * drive permission, and the re-check when a prepared step is replayed on resume.
 */

function toolPermissionCode(ToolExecutionResult $result): ?string
{
    return $result->isError() ? $result->error?->code : null;
}

function toolPermissionReader(TextCommandFixture $fixture): CallContext
{
    $reader = TestActor::query()->create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($reader), RoleRegistry::READER));

    return new CallContext(
        $fixture->context->tenantId,
        $fixture->context->projectScope,
        'user/'.$reader->getKey(),
        driveId: $fixture->context->driveId,
        actor: $reader,
    );
}

test('a reader can read a document but cannot describe or prepare an edit command on it', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $port = $this->app->make(OfficeToolPort::class)->forContext(toolPermissionReader($fixture));
    $id = $fixture->node->id;

    $read = $port->call('office_read', ['resource_id' => $id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']], 'k-read');
    expect(toolPermissionCode($read))->toBeNull();

    $describe = $port->call('office_describe', ['resource_id' => $id, 'command' => 'text.replace_exact@1'], 'k-describe');
    $prepare = $port->call('office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => (string) $read->value['read_token'],
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], 'k-prepare');

    expect(toolPermissionCode($describe))->toBe('vaulter.not_found.resource_unavailable')
        ->and(toolPermissionCode($prepare))->toBe('vaulter.not_found.resource_unavailable');
});

test('commands outside the profile or not installed are refused before the office is called', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $registry = app(OfficeRegistry::class);
    $command = $registry->command('text.replace_exact@1');
    $owner = $registry->ownerFor('text.replace_exact@1', 'snapshot');
    $filtered = $this->freshRegistry();
    $filtered->registerCommand($command);
    $filtered->registerOwner('text.replace_exact@1', 'snapshot', $owner);
    Config::set('vaulter-ai.profiles.documents.commands', ['text.replace_exact@1', 'text.insert_block@1']);
    $port = $this->app->make(OfficeToolPort::class)->forContext($fixture->context);
    $describe = fn (string $command, string $key): ToolExecutionResult => $port->call('office_describe', [
        'resource_id' => $fixture->node->id,
        'command' => $command,
    ], $key);

    expect(toolPermissionCode($describe('text.replace_exact@1', 'k-ok')))->toBeNull();
    foreach ([
        'text.delete_block@1' => 'vaulter.permission.resource_unavailable',
        'text.insert_block@1' => 'vaulter.not_found.resource_unavailable',
    ] as $command => $code) {
        $tool = $describe($command, $command);
        $wire = $fixture->call(OfficeOperation::Describe, ['command' => $command]);
        expect($wire->errorCode)->toBe(ErrorCode::ResourceUnavailable)
            ->and(toolPermissionCode($tool))->toBe($code)
            ->and($tool->error?->context['next_action'])->toBe('stop');
    }
});

test('missing authentication and a resource-scoped port deny tool calls with stop', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $port = app(OfficeToolPort::class);
    $missing = $port->call('office_search', ['query' => ''], 'k-missing');
    expect(toolPermissionCode($missing))->toBe('vaulter.permission.authentication_required')
        ->and($missing->error?->context['next_action'])->toBe('stop');
    $scoped = $port->forContext($fixture->context, resources: []);
    foreach ([
        ['office_search', ['query' => 'Договор']],
        ['office_read', ['resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']]],
    ] as [$tool, $arguments]) {
        $denied = $scoped->call($tool, $arguments, $tool);
        expect(toolPermissionCode($denied))->toBe('vaulter.not_found.resource_unavailable')
            ->and($denied->error?->context['next_action'])->toBe('stop')
            ->and($denied->value)->toBeNull();
    }
});

test('a visible resource with an incompatible write mode reports unsupported content', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $this->mock(CommandWriteCapability::class)->shouldReceive('canWrite')->andReturn(false);
    $port = app(OfficeToolPort::class)->forContext($fixture->context);
    $arguments = ['resource_id' => $fixture->node->id, 'command' => 'text.replace_exact@1'];
    $tool = $port->call('office_describe', $arguments, 'incompatible-mode');
    $fixture->authorizeHttp();
    $this->withToken('scenario-test-token')->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1, 'operation' => 'office.describe', 'input' => $arguments,
    ])->assertUnprocessable()->assertJsonPath('error.code', 'unsupported_content')->assertJsonPath('error.next_action', 'stop');
    expect($tool->error?->context['next_action'])->toBe('stop');
    expect(toolPermissionCode($tool))->toEndWith('.unsupported_content');
});

test('tool commit with a stale host revision writes no action step and pending keeps await_approval', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    Config::set('vaulter-ai.profiles.documents.require_host_revision', true);
    Config::set('vaulter-ai.profiles.documents.revision', 'P3');
    $proposal = $fixture->prepare();
    $run = app(Runs::class)->createOrFind($fixture->context, 'agentools', 'strict-tool', 'P3', []);
    $current = new CallContext(
        $fixture->context->tenantId, $fixture->context->projectScope, $fixture->context->effectiveSubject,
        policyRevision: '2', driveId: $fixture->context->driveId, actor: $fixture->actor,
    );
    $port = app(OfficeToolPort::class);
    $input = ['resource_id' => $fixture->node->id, 'proposal_id' => $proposal->proposal_id, 'digest' => $proposal->digest];
    $stale = $port->forContext($current, $run->runId)->call('office_commit', $input, 'stale');
    $db = app(OfficeDatabase::class);
    expect(toolPermissionCode($stale))->toBe('vaulter.precondition.scope_changed')
        ->and($stale->error?->context['next_action'])->toBe('reread')
        ->and($db->query('ai_run_steps')->count())->toBe(0)
        ->and($db->query('ai_owner_routes')->count())->toBe(0);
    $pending = $port->forContext($fixture->context, $run->runId)->call('office_commit', $input, 'pending');
    expect(toolPermissionCode($pending))->toBe('vaulter.permission.approval_required')
        ->and($pending->error?->context['next_action'])->toBe('await_approval')
        ->and($db->query('ai_owner_routes')->count())->toBe(0);
});

test('tool status and verify distinguish unknown commands, hidden receipts and missing evidence', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $proposal = $fixture->prepare();
    $executed = $fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal));
    $receipt = $executed->result->receipt_id;
    $port = app(OfficeToolPort::class)->forContext($fixture->context);
    $fixture->authorizeHttp();
    $http = fn (string $operation, array $input) => $this->withToken('scenario-test-token')
        ->postJson('/api/vaulter-ai/v1/operations', ['version' => 1, 'operation' => $operation, 'input' => $input]);
    $resource = ['resource_id' => $fixture->node->id];
    $verify = ['mode' => 'at_commit', 'receipt_id' => $receipt] + $resource;
    $unknown = $port->call('office_status', $resource + ['command_id' => 'unknown'], 'k-unknown');
    $foreign = $port->call('office_verify', ['receipt_id' => 'unknown'] + $verify, 'k-foreign-receipt');
    $http('office.status', $resource + ['command_id' => 'unknown'])->assertNotFound()
        ->assertJsonPath('error.code', 'operation_unknown')->assertJsonPath('error.next_action', 'retry_same');
    $http('office.verify', ['receipt_id' => 'unknown'] + $verify)->assertNotFound()
        ->assertJsonPath('error.code', 'resource_unavailable')->assertJsonPath('error.next_action', 'stop');
    expect(toolPermissionCode($unknown))->toBe('vaulter.unavailable.operation_unknown')
        ->and($unknown->error?->context['next_action'])->toBe('retry_same')
        ->and(toolPermissionCode($foreign))->toBe('vaulter.not_found.resource_unavailable')
        ->and($foreign->error?->context['next_action'])->toBe('stop');

    app(VaulterDatabase::class)->connection()->table('v_ai_text_command_evidence')->delete();
    $missing = $port->call('office_verify', $verify, 'k-missing-evidence');
    $http('office.verify', $verify)->assertStatus(410)
        ->assertJsonPath('error.code', 'evidence_unavailable')->assertJsonPath('error.next_action', 'inspect_history');
    expect(toolPermissionCode($missing))->toBe('vaulter.precondition.evidence_unavailable')
        ->and($missing->error?->context['next_action'])->toBe('inspect_history');

    $fixture->revoke();
    $status = $port->call('office_status', $resource + ['command_id' => 'edit-1'], 'k-hidden-status');
    $hidden = $port->call('office_verify', $verify, 'k-hidden-verify');
    foreach (['office.status' => $resource + ['command_id' => 'edit-1'], 'office.verify' => $verify] as $operation => $input) {
        $http($operation, $input)->assertNotFound()
            ->assertJsonPath('error.code', 'resource_unavailable')->assertJsonPath('error.next_action', 'stop');
    }
    foreach ([$status, $hidden] as $result) {
        expect(toolPermissionCode($result))->toBe('vaulter.not_found.resource_unavailable')
            ->and($result->error?->context['next_action'])->toBe('stop');
    }
});

test('replaying a prepared step re-checks its arguments and the caller access', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $run = $this->app->make(Runs::class)->createOrFind($fixture->context, 'agentools', 'evt-replay', 'rev-1', ['prompt' => '']);
    $port = $this->app->make(OfficeToolPort::class)->forContext($fixture->context, $run->runId);
    $id = $fixture->node->id;
    $read = $port->call('office_read', ['resource_id' => $id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']], 'k-read');
    $prepare = fn (string $replacement): ToolExecutionResult => $port->call('office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => (string) $read->value['read_token'],
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => $replacement],
    ], 'k-prepare');

    $first = $prepare('30');
    expect(toolPermissionCode($first))->toBeNull();

    // Same key and arguments: the stored proposal comes back instead of a second one.
    expect($prepare('30')->value['proposal_id'] ?? null)->toBe($first->value['proposal_id'])
        // Same key, other arguments: refused rather than silently returning the old proposal.
        ->and(toolPermissionCode($prepare('45')))->toBe('vaulter.conflict.idempotency_conflict');

    $fixture->revoke();
    expect(toolPermissionCode($prepare('30')))->toBe('vaulter.not_found.resource_unavailable');
});

test('a failed prepare can succeed once under the same key and replay the recorded proposal', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $context = $fixture->context;
    $runs = app(Runs::class);
    $run = $runs->createOrFind($context, 'agentools', 'evt-retry', 'rev-1', []);
    $port = app(OfficeToolPort::class)->forContext($context, $run->runId);
    $resource = $fixture->node->id;
    $read = fn () => $fixture->call(OfficeOperation::Read, [
        'selector' => (object) ['kind' => 'text_block', 'block_id' => 'p42'],
    ])->result->read_token;
    $input = [
        'resource_id' => $resource, 'command' => 'text.replace_exact@1', 'read_token' => $read(),
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ];
    $this->fixedClock->advanceSeconds(901);
    expect(toolPermissionCode($port->call('office_prepare', $input, 'prepare')))->toBe('vaulter.precondition.read_token_expired');
    $failed = $runs->findStepByActionKey($context, $run->runId, 'prepare');
    expect($failed->state)->toBe('failed')->and($failed->safeError)->toBe('read_token_expired');

    $input['read_token'] = $read();
    // The successful retry must persist its own argument encoding for exact replay.
    $input['arguments'] = array_reverse($input['arguments'], true);
    $other = ['resource_id' => app(OfficeDatabase::class)->newUuid()] + $input;
    $describe = ['resource_id' => $resource, 'command' => $input['command']];
    expect(toolPermissionCode($port->call('office_prepare', $other, 'prepare')))->toBe('vaulter.conflict.idempotency_conflict')
        ->and(toolPermissionCode($port->call('office_describe', $describe, 'prepare')))->toBe('vaulter.conflict.idempotency_conflict');

    $result = $port->call('office_prepare', $input, 'prepare');
    $step = $runs->findStepByActionKey($context, $run->runId, 'prepare');
    expect($result->isError())->toBeFalse()
        ->and($step->stepId)->toBe($failed->stepId)
        ->and($step->state)->toBe('finished')
        ->and($step->safeError)->toBeNull()
        ->and($step->proposalId)->toBe($result->value['proposal_id'])
        ->and($step->resumeInput['arguments'])->toBe(json_encode($input['arguments'], JSON_THROW_ON_ERROR))
        ->and($step->compactResult['result'])->toBe($result->value)
        ->and($port->call('office_prepare', $input, 'prepare')->value)->toBe($result->value)
        ->and($runs->listSteps($context, $run->runId))->toHaveCount(1)
        ->and(app(OfficeDatabase::class)->query('ai_proposals')->count())->toBe(1);
});

test('a fresh read after token expiration cannot replay an earlier proposal under the same action key', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $context = new CallContext(
        $fixture->context->tenantId, $fixture->context->projectScope, $fixture->context->effectiveSubject,
        'office-pilot', 'H41', $fixture->context->driveId, $fixture->actor,
    );
    $run = app(Runs::class)->createOrFind($context, 'agentools', 'evt-fresh-read', 'P3', []);
    $port = app(OfficeToolPort::class)->forContext($context, $run->runId);
    $resourceId = $fixture->node->id;
    $read = fn (string $key): ToolExecutionResult => $port->call('office_read', [
        'resource_id' => $resourceId, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ], $key);
    $prepare = fn (string $token, string $key): ToolExecutionResult => $port->call('office_prepare', [
        'resource_id' => $resourceId, 'command' => 'text.replace_exact@1', 'read_token' => $token,
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], $key);

    $originalToken = $read('read-original')->value['read_token'];
    $original = $prepare($originalToken, 'prepare-original');
    expect($original->isError())->toBeFalse()
        ->and($prepare($originalToken, 'prepare-original')->value)->toBe($original->value);

    $this->fixedClock->advanceSeconds(901);
    expect(toolPermissionCode($prepare($originalToken, 'prepare-expired')))->toBe('vaulter.precondition.read_token_expired');
    $freshToken = $read('read-fresh')->value['read_token'];
    expect($freshToken)->not->toBe($originalToken);
    $replay = $prepare($freshToken, 'prepare-original');
    expect(toolPermissionCode($replay))->toBe('vaulter.conflict.idempotency_conflict')
        ->and($replay->error?->context['next_action'])->toBe('stop')
        ->and($replay->value)->toBeNull()
        ->and(app(OfficeDatabase::class)->query('ai_proposals')->count())->toBe(1);

    $fresh = $prepare($freshToken, 'prepare-fresh');
    expect($fresh->isError())->toBeFalse()
        ->and($fresh->value['proposal_id'])->not->toBe($original->value['proposal_id'])
        ->and($fresh->value['digest'])->not->toBe($original->value['digest']);
});

test('a commit tool call without its proposal reference is rejected as invalid input', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $port = $this->app->make(OfficeToolPort::class)->forContext($fixture->context);

    expect(toolPermissionCode($port->call('office_commit', ['resource_id' => $fixture->node->id, 'digest' => 'd'], 'k-commit')))
        ->toBe('vaulter.validation.invalid_input');
});

test('replaying a prepared step under its key for another command is an idempotency conflict', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    Config::set('vaulter-ai.profiles.documents.commands', ['text.replace_exact@1', 'text.delete_block@1']);
    $run = $this->app->make(Runs::class)->createOrFind($fixture->context, 'agentools', 'evt-replay-other', 'rev-1', ['prompt' => '']);
    $port = $this->app->make(OfficeToolPort::class)->forContext($fixture->context, $run->runId);
    $id = $fixture->node->id;
    $read = $port->call('office_read', ['resource_id' => $id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']], 'k-read');
    $arguments = ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'];
    $prepare = fn (string $command): ToolExecutionResult => $port->call('office_prepare', [
        'resource_id' => $id, 'command' => $command, 'read_token' => (string) $read->value['read_token'], 'arguments' => $arguments,
    ], 'k-prepare');

    expect(toolPermissionCode($prepare('text.replace_exact@1')))->toBeNull()
        ->and(toolPermissionCode($prepare('text.delete_block@1')))->toBe('vaulter.conflict.idempotency_conflict');
});

test('replaying a prepared step whose proposal is gone does not hand back the stale proposal', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $run = $this->app->make(Runs::class)->createOrFind($fixture->context, 'agentools', 'evt-replay-gone', 'rev-1', ['prompt' => '']);
    $port = $this->app->make(OfficeToolPort::class)->forContext($fixture->context, $run->runId);
    $id = $fixture->node->id;
    $read = $port->call('office_read', ['resource_id' => $id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']], 'k-read');
    $prepare = fn (): ToolExecutionResult => $port->call('office_prepare', [
        'resource_id' => $id,
        'command' => 'text.replace_exact@1',
        'read_token' => (string) $read->value['read_token'],
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], 'k-prepare');

    $first = $prepare();
    expect(toolPermissionCode($first))->toBeNull();

    $this->app->make(OfficeDatabase::class)->query('ai_proposals')->where('proposal_id', $first->value['proposal_id'])->delete();
    expect(toolPermissionCode($prepare()))->toBe('vaulter.not_found.resource_unavailable');
});

test('AgenTools projects and validates the same enabled comment version as Office', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    Config::set('vaulter-ai.profiles.documents.commands', ['text.add_comment@1']);
    $descriptor = app(OfficeToolDescriptorRegistry::class)->forContext($fixture->context)->descriptor('office_prepare');
    expect(json_encode($descriptor->inputSchema, JSON_THROW_ON_ERROR))->toContain('text.add_comment@1');
    $id = $fixture->node->id;
    $port = app(OfficeToolPort::class)->forContext($fixture->context);
    $read = $port->call('office_read', ['resource_id' => $id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']], 'read');
    $result = $port->call('office_prepare', [
        'resource_id' => $id,
        'command' => 'text.add_comment@1',
        'read_token' => $read->value['read_token'],
        'arguments' => ['block_id' => 'p42', 'body' => 'Hello'],
    ], 'comment');
    expect(toolPermissionCode($result))->toBeNull()
        ->and($result->value['approval'])->toBe('human');
});

<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vaulter\Ai\Collaboration\Tests\Support\LiveJournalTestCase;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\DeleteBlock;
use Vaulter\Ai\Documents\Commands\InsertBlock;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

class PilotLiveJournalTestCase extends LiveJournalTestCase
{
    protected bool $verifyThroughHubHttp = false;
}

uses(PilotLiveJournalTestCase::class);

beforeEach(function (): void {
    $this->contract = json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/pilot-contract-v1.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->fixture = new TextCommandFixture($this->app, automatic: false, document: $this->contract['seed']);
    $this->reviewer = TestActor::query()->create(['name' => 'Reviewer', 'email' => 'journal-reviewer@example.test']);
    $fixture = $this->fixture;
    $root = $fixture->drive->root()->id;
    $this->reviewerGrant = $fixture->drive->access()->grant($root, new GrantInput(Subject::ofModel($this->reviewer), RoleRegistry::WRITER));
    $reviewer = new CallContext('61', 'default', 'user/'.$this->reviewer->getKey(), driveId: $fixture->context->driveId, actor: $this->reviewer, attributes: ['can_approve' => true]);
    $this->app->instance(CallContextResolver::class, new class($fixture->context, $reviewer) implements CallContextResolver
    {
        public function __construct(private readonly CallContext $initiator, private readonly CallContext $reviewer) {}

        public function resolve(Request $request): ?CallContext
        {
            return match ($request->bearerToken()) {
                'initiator' => $this->initiator,
                'reviewer' => $this->reviewer,
                default => null,
            };
        }
    });
    $this->app->instance(ApprovedCommandContextResolver::class, new class($fixture->context) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $initiator) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $tenantId === $this->initiator->tenantId ? $this->initiator : null;
        }
    });
    Bus::fake([DispatchApprovedCommand::class]);
    $this->open = fn () => Documents::in($fixture->drive->actingAs($fixture->actor))->collaborationSession($fixture->node);
    $this->decide = fn (object $proposal) => $this->postJson(
        route('vaulter-ai.workspace.proposals.decide', ['id' => $proposal->proposal_id]),
        ['digest' => $proposal->digest] + $this->contract['requests']['human_decision_body'],
        ['Authorization' => 'Bearer reviewer'],
    );
    $this->dispatch = function (object $proposal): string {
        $job = Bus::dispatched(DispatchApprovedCommand::class)->first();
        expect($job)->toBeInstanceOf(DispatchApprovedCommand::class);
        $this->app->call([$job, 'handle']);

        return $this->getJson(route('vaulter-ai.workspace.proposals.show', ['id' => $proposal->proposal_id]), [
            'Authorization' => 'Bearer initiator',
        ])->assertOk()->json('data.execution.command_id');
    };
    $this->status = fn (string $id) => $fixture->call(OfficeOperation::Status, ['command_id' => $id]);
    $this->cases = array_column($this->contract['cases'], null, 'id');
    $this->record = static function (string $case, array $outcome): void {
        $path = getenv('VAULTER_PILOT_LIVE_EVIDENCE');
        if (is_string($path) && $path !== '') {
            file_put_contents($path, json_encode(['case' => $case] + $outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
        }
    };
});

test('pilot advertises text writes for the current document mode and fences snapshot plans and full PUT', function (): void {
    $fixture = $this->fixture;
    $capability = $this->app->make(CommandWriteCapability::class);
    $directory = $this->app->make(ResourceDirectory::class);
    $registry = $this->app->make(OfficeRegistry::class);
    $commands = [ReplaceExact::COMMAND, InsertBlock::COMMAND, DeleteBlock::COMMAND];
    $available = function () use ($fixture, $capability, $directory, $registry, $commands): array {
        $resource = $directory->findAccessible($fixture->context, $fixture->node->id, 'edit');

        return array_map(fn (string $command) => $capability->canWrite($fixture->context, $resource, $registry->command($command)->descriptor()), $commands);
    };
    expect($available())->toBe([true, true, true]);
    $old = $fixture->prepare();
    $snapshot = $fixture->snapshot();
    $session = ($this->open)();
    expect($session->generation)->toBeGreaterThan($snapshot->epoch)
        ->and($available())->toBe([true, false, false]);
    $fresh = $fixture->prepare();
    expect($fresh->base->generation)->toBe($session->generation);
    $forbidden = [
        InsertBlock::COMMAND => ['anchor_block_id' => 'p42', 'position' => 'after', 'block_type' => 'paragraph', 'text' => 'test'],
        DeleteBlock::COMMAND => ['block_id' => 'p42'],
    ];
    foreach ($forbidden as $command => $arguments) {
        $read = $fixture->call(OfficeOperation::Read, ['selector' => (object) $this->contract['requests']['read']['input']['selector']]);
        expect($read->ok)->toBeTrue()
            ->and($fixture->call(OfficeOperation::Prepare, ['command' => $command, 'read_token' => $read->result->read_token, 'arguments' => (object) $arguments])->errorCode)
            ->toBe(ErrorCode::UnsupportedContent);
    }

    ($this->decide)($old)->assertStatus(409)->assertJsonPath('error.code', 'generation_changed');
    $url = '/api/vaulter/v1/documents/'.$fixture->node->id.'/content';
    $head = $this->actingAs($this->reviewer)->getJson($url)->assertOk();
    $this->putJson($url, ['content' => $this->contract['seed']], ['If-Match' => $head->headers->get('ETag')])
        ->assertConflict()->assertJsonPath('code', 'document_command_required');
});

test('pilot settles the original journal intent against the latest room base', function (string $case): void {
    ($this->open)();
    $proposal = $this->fixture->prepare();
    ($this->decide)($proposal)->assertOk()->assertJsonPath('data.won', true);
    $id = ($this->dispatch)($proposal);
    expect(($this->status)($id)->result->state)->toBe('running');
    $claim = $this->hubAcquireAndClaimNext((string) Str::uuid());
    $row = DB::table('v_collaboration_commands')->where('command_id', $id);
    expect((int) $row->value('read_position'))->toBe($proposal->base->position)
        ->and($claim['generation'])->toBe($proposal->base->generation)
        ->and($claim['command']['intent']['atomic_effects'])->toHaveCount(1);

    if ($case !== 'lost_response') {
        $edit = $this->cases[$case]['human_edit'];
        $claim['head_seq'] = $this->hubAppendConcurrentTextEdit($claim, $edit['block_id'], 'overwrite_target',
            ['expected' => $edit['before'], 'replacement' => $edit['after']], 0x80000001);
    }
    $settled = $this->hubSettleReplacementCommit($claim)->assertOk();
    if ($case === 'lost_response') {
        ($this->decide)($proposal)->assertOk()->assertJsonPath('data.won', false)->assertJsonPath('data.proposal.execution.command_id', $id);
        expect(DB::table('v_ai_dispatches')->where('proposal_id', $proposal->proposal_id)->count())->toBe(1);
    }
    $expected = $this->cases[$case]['expected'];
    $status = ($this->status)($id);
    expect($status->result->state)->toBe($expected['status'])
        ->and($row->count())->toBe(1)
        ->and((int) $row->value('read_position'))->toBe($proposal->base->position)
        ->and((int) $row->value('base_seq'))->toBe($claim['head_seq'])
        ->and((clone $row)->whereNotNull('receipt_id')->count())->toBe($expected['receipts']);
    $document = $this->hubReadJournal($claim['node_id'], $claim['generation']);
    [$target, $neighbor] = $document['content'];
    $text = static fn (array $block): string => implode('', array_column($block['content'], 'text'));
    expect($text($target))->toBe($expected['target_text'])
        ->and($text($neighbor))->toBe($expected['neighbor_text'])
        ->and(array_column($target['content'][1]['marks'], 'type'))->toBe($expected['target_marks']);
    ($this->record)($case, [
        'command_id' => $id,
        'receipt_sha256' => $settled->json('receipt_id') === null ? null : hash('sha256', $settled->json('receipt_id')),
        'read_marker' => $proposal->base,
        'base_seq' => $claim['head_seq'],
        'to_seq' => $settled->json('to_seq'),
        'state' => $settled->json('state'),
        'reason' => $settled->json('rejection_code'),
        'target' => $text($target),
        'neighbor' => $text($neighbor),
    ]);
    if ($case === 'same_target') {
        expect($status->result->reason)->toBe('precondition_failed')
            ->and($row->value('to_seq'))->toBeNull();

        return;
    }
    $receipt = $settled->json('receipt_id');
    expect($status->result->receipt_id)->toBe($receipt)
        ->and($status->result->marker->position)->toBe($claim['head_seq'] + 1);
    $proof = $this->fixture->call(OfficeOperation::Verify, ['receipt_id' => $receipt, 'mode' => 'at_commit']);
    expect($proof->result->outcome)->toBe('passed')
        ->and($proof->result->checks[0]->actual)->toBe('30')
        ->and($proof->result->checks[1]->actual)->toBe(['bold']);
    $evidence = json_decode($row->value('evidence'), true, flags: JSON_THROW_ON_ERROR);
    expect($evidence['ranges'][0]['start_utf16'])->toBe($this->contract['target_selector']['from_utf16']);

    $this->fixture->revoke();
    expect(($this->status)($id)->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($this->fixture->call(OfficeOperation::Verify, ['receipt_id' => $receipt, 'mode' => 'at_commit'])->errorCode)
        ->toBe(ErrorCode::ResourceUnavailable)
        ->and($row->value('receipt_id'))->toBe($receipt);
})->with(['neighbor', 'same_target', 'lost_response']);

test('a live move under a read-only ancestor rejects the approved replacement without a receipt', function (): void {
    $this->app['config']->set('vaulter-ai.content_protection.read_only_types', ['blockquote']);
    ($this->open)();
    $proposal = $this->fixture->prepare();
    ($this->decide)($proposal)->assertOk()->assertJsonPath('data.won', true);
    $id = ($this->dispatch)($proposal);
    $claim = $this->hubAcquireAndClaimNext((string) Str::uuid());
    expect($claim['command']['intent']['preconditions'][1])->toEqual([
        'block_id' => 'p42',
        'ancestor_version' => 1,
        'ancestor_attributes' => [[]],
        'expected_ancestor_hash' => hash('sha256', '[["doc",[]]]'),
    ]);
    $original = $this->hubReadJournal($claim['node_id'], $claim['generation'])['content'][0];
    $claim['head_seq'] = $this->hubAppendConcurrentTextEdit($claim, 'p42', 'wrap_blockquote', [], 0x80000001);
    $moved = $this->hubReadJournal($claim['node_id'], $claim['generation']);
    expect($moved['content'][0]['type'])->toBe('blockquote')
        ->and($moved['content'][0]['content'][0])->toEqual($original);

    $this->hubSettleReplacementCommit($claim)->assertOk();
    $status = ($this->status)($id)->result;
    expect($status->state)->toBe('rejected')
        ->and($status->reason)->toBe('precondition_failed')
        ->and($status->receipt_id ?? null)->toBeNull()
        ->and($this->hubReadJournal($claim['node_id'], $claim['generation']))->toBe($moved);
});

test('pilot restore rejects an approved live plan from the previous generation', function (): void {
    $initial = $this->fixture->snapshot();
    $session = ($this->open)();
    $proposal = $this->fixture->prepare();
    ($this->decide)($proposal)->assertOk();
    $url = '/api/vaulter/v1/documents/'.$this->fixture->node->id;
    $head = $this->actingAs($this->reviewer)->getJson($url.'/content')->assertOk();
    $this->postJson($url.'/revisions/'.$initial->headRevisionId.'/restore', [], [
        'If-Match' => $head->headers->get('ETag'), 'Idempotency-Key' => 'pilot-live-restore',
    ])->assertOk()->assertJsonPath('data.collab_epoch', $session->generation + 1);
    $status = ($this->status)(($this->dispatch)($proposal));
    $fresh = ($this->open)();
    expect($status->result->state)->toBe('rejected')
        ->and($status->result->reason)->toBe('generation_changed')
        ->and(DB::table('v_collaboration_commands')->whereNotNull('receipt_id')->count())->toBe(0)
        ->and($fresh->generation)->toBeGreaterThan($session->generation)
        ->and($this->fixture->prepare()->base->generation)->toBe($fresh->generation);
    ($this->record)('restore', ['initial_generation' => $session->generation, 'fresh_generation' => $fresh->generation, 'state' => $status->result->state, 'reason' => $status->result->reason]);
});

test('pilot rechecks both participants before deciding a live proposal', function (string $actor): void {
    ($this->open)();
    $proposal = $this->fixture->prepare();
    if ($actor === 'initiator') {
        $this->fixture->revoke();
    } else {
        $this->fixture->drive->access()->revoke($this->fixture->drive->root()->id, $this->reviewerGrant->id);
    }
    ($this->decide)($proposal)->assertNotFound()->assertJsonPath('error.code', 'resource_unavailable');
    Bus::assertNotDispatched(DispatchApprovedCommand::class);
    expect(DB::table('v_collaboration_commands')->count())->toBe(0);
    ($this->record)('revoked', ['actor' => $actor, 'effect_count' => 0, 'reason' => 'resource_unavailable']);
})->with(['initiator', 'reviewer']);

test('pilot revocation after registration prevents settlement from writing', function (): void {
    ($this->open)();
    $proposal = $this->fixture->prepare();
    ($this->decide)($proposal)->assertOk();
    $id = ($this->dispatch)($proposal);
    $claim = $this->hubAcquireAndClaimNext((string) Str::uuid());
    $this->fixture->revoke();

    $this->hubSettleReplacementCommit($claim)->assertOk()
        ->assertJsonPath('state', 'rejected')
        ->assertJsonPath('rejection_code', 'edit_revoked')
        ->assertJsonPath('receipt_id', null)
        ->assertJsonPath('to_seq', null);
    $document = $this->hubReadJournal($claim['node_id'], $claim['generation']);
    expect($document['content'][0]['content'][1]['text'])->toBe('15')
        ->and(($this->status)($id)->errorCode)->toBe(ErrorCode::ResourceUnavailable);
    ($this->record)('revoked_after_registration', ['command_id' => $id, 'generation' => $claim['generation'], 'base_seq' => $claim['head_seq'], 'receipt_count' => 0]);
});

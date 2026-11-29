<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\ProposalSuggestionPort;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Operations\Commit;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Protocol\ProposalDigest;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

beforeEach(function (): void {
    $this->pilot = json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/pilot-contract-v1.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->fixture = new TextCommandFixture($this->app, automatic: false, document: $this->pilot['seed']);
    $root = $this->fixture->drive->root()->id;
    $this->reviewer = TestActor::query()->create(['name' => 'Reviewer', 'email' => 'pilot-reviewer@example.test']);
    $this->reader = TestActor::query()->create(['name' => 'Reader', 'email' => 'pilot-reader@example.test']);
    $this->reviewerGrant = $this->fixture->drive->access()->grant($root, new GrantInput(Subject::ofModel($this->reviewer), RoleRegistry::WRITER));
    $this->fixture->drive->access()->grant($root, new GrantInput(Subject::ofModel($this->reader), RoleRegistry::READER));

    $context = $this->fixture->context;
    $initiator = new CallContext(
        $context->tenantId, $context->projectScope, $context->effectiveSubject,
        driveId: $context->driveId, actor: $context->actor, attributes: ['can_approve' => false],
    );
    $reviewer = new CallContext(
        $initiator->tenantId, $initiator->projectScope, 'user/'.$this->reviewer->getKey(),
        driveId: $initiator->driveId, actor: $this->reviewer, attributes: ['can_approve' => true],
    );
    $this->app->instance(CallContextResolver::class, new class($initiator, $reviewer) implements CallContextResolver
    {
        public function __construct(private readonly CallContext $initiator, private readonly CallContext $reviewer) {}

        public function resolve(Request $request): ?CallContext
        {
            return match ($request->bearerToken()) {
                'pilot-initiator' => $this->initiator,
                'pilot-reviewer' => $this->reviewer,
                default => null,
            };
        }
    });
    $this->app->instance(ApprovedCommandContextResolver::class, new class($initiator) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $initiator) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $tenantId === $this->initiator->tenantId ? $this->initiator : null;
        }
    });
    Bus::fake([DispatchApprovedCommand::class]);

    $this->caseById = array_column($this->pilot['cases'], null, 'id');
    $this->contentUrl = '/api/vaulter/v1/documents/'.$this->fixture->node->id.'/content';
    $this->sdk = function (array $request): array {
        $request['input']['resource_id'] = $this->fixture->node->id;
        $result = $this->postJson('/api/vaulter-ai/v1/operations', $request, ['Authorization' => 'Bearer pilot-initiator'])->json();
        $wire = json_decode(json_encode($result, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        expect($this->app->make(WireValidator::class)->isValidMessage($wire))->toBeTrue();

        return $result;
    };
    $this->card = fn (string $id, string $actor = 'pilot-initiator'): TestResponse => $this
        ->getJson(route($this->pilot['requests']['workspace_lookup']['route'], ['id' => $id]), ['Authorization' => 'Bearer '.$actor]);
    $this->decide = function (array $proposal, array $overrides = []): TestResponse {
        $body = $overrides + ['digest' => $proposal['digest']] + $this->pilot['requests']['human_decision_body'];

        return $this->postJson(route('vaulter-ai.workspace.proposals.decide', ['id' => $proposal['proposal_id']]),
            $body, ['Authorization' => 'Bearer pilot-reviewer']);
    };
    $this->runDispatch = function (string $proposalId, int $index = 0): void {
        $jobs = Bus::dispatched(DispatchApprovedCommand::class, fn (DispatchApprovedCommand $job): bool => $job->proposalId === $proposalId);
        expect($jobs->get($index))->toBeInstanceOf(DispatchApprovedCommand::class);
        $this->app->call([$jobs->get($index), 'handle']);
    };
    $this->read = function (array $request): array {
        // A lagging projector is allowed to retry the exact same request.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $response = ($this->sdk)($request);
            if (($response['error']['code'] ?? null) !== 'projection_pending') {
                expect($response['ok'])->toBeTrue();

                return $response['result'];
            }
            usleep(10_000);
        }
        throw new RuntimeException('projection_pending after five reads of the pilot contract');
    };
    $this->prepare = function (): array {
        $read = ($this->read)($this->pilot['requests']['read']);
        $snapshot = $this->fixture->snapshot();
        expect($read['marker'])->toBe(['generation' => $snapshot->epoch, 'position' => $snapshot->stateVersion])
            ->and($read['truncated'])->toBeFalse()
            ->and($read['data']['kind'])->toBe('text_block')
            ->and($read['data']['block_id'])->toBe($this->pilot['target_selector']['block_id'])
            ->and(implode('', array_column($read['data']['segments'], 'text')))->toBe($this->caseById['restore']['expected']['target_text']);
        $marks = array_values(array_filter($read['data']['segments'], fn (array $run): bool => $run['marks'] !== []));
        expect($marks)->toBe([['text' => '15', 'marks' => ['bold']]]);

        $request = $this->pilot['requests']['prepare'];
        $request['input']['read_token'] = $read['read_token'];
        $response = ($this->sdk)($request);
        expect($response['ok'])->toBeTrue();
        $proposal = $response['result'];
        $request['input']['resource_id'] = $this->fixture->node->id;
        $input = json_decode(json_encode($request['input'], JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(json_encode($proposal, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        expect($proposal['proposal_id'])->toBeUuid()
            ->and($proposal['approval'])->toBe($this->pilot['approval_mode'])
            ->and($proposal['base'])->toBe($read['marker'])
            ->and($proposal['digest'])->toBe(ProposalDigest::digest($input, $result))
            ->and(new DateTimeImmutable($proposal['expires_at']))->toBeGreaterThan($this->fixedClock->now());

        $diff = ($this->card)($proposal['proposal_id'], 'pilot-reviewer')->assertOk()
            ->assertJsonPath('data.approval.can_approve', true)->json('data.diff');
        ($this->card)($proposal['proposal_id'])->assertOk()->assertJsonPath('data.approval.can_approve', false);
        $target = $this->pilot['target_selector'];
        $units = fn (string $text): int => intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
        expect($diff['block_id'])->toBe($target['block_id'])
            ->and($diff['start_utf16'])->toBe($target['from_utf16'])
            ->and($diff['start_utf16'] + $units($diff['expected']))->toBe($target['to_utf16'])
            ->and($units($diff['before_segments'][0]['text']))->toBe($target['from_utf16'])
            ->and($diff['before_segments'][1])->toBe(['text' => '15', 'marks' => [['type' => 'bold']]])
            ->and($diff['after_segments'][1])->toBe(['text' => '30', 'marks' => [['type' => 'bold']]]);

        return $proposal;
    };
    $this->humanEdit = function (array $edit): TestResponse {
        $head = $this->actingAs($this->reviewer)->getJson($this->contentUrl)->assertOk();
        $tag = $head->headers->get('ETag');
        expect($tag)->toBeString()->toStartWith('"');
        $content = $head->json('data.content');
        foreach ($content['content'] as &$block) {
            if ($block['attrs']['blockId'] === $edit['block_id']) {
                foreach ($block['content'] as &$run) {
                    if ($run['text'] === $edit['before']) {
                        $run['text'] = $edit['after'];
                    }
                }
                unset($run);
            }
        }
        unset($block);

        return $this->putJson($this->contentUrl, ['content' => $content], ['If-Match' => $tag])->assertOk();
    };
    $this->status = function (string $commandId): array {
        $status = $this->pilot['requests']['status'];
        $status['input']['command_id'] = $commandId;

        return ($this->sdk)($status);
    };
    $this->verifyReceipt = function (array $status): void {
        $request = $this->pilot['requests']['verify'];
        $request['input']['receipt_id'] = $status['receipt_id'];
        $verify = ($this->sdk)($request);
        expect($verify['ok'])->toBeTrue()
            ->and($verify['result']['outcome'])->toBe($this->caseById['neighbor']['expected']['at_commit'])
            ->and($verify['result']['marker'])->toBe($status['marker'])
            ->and($verify['result']['checks'])->toBe([
                ['name' => 'text_exact', 'passed' => true, 'actual' => '30'],
                ['name' => 'marks', 'passed' => true, 'actual' => ['bold']],
            ]);
    };
    $this->owner = $this->app->make(VaulterDatabase::class)->connection();
    $this->office = $this->app->make(OfficeDatabase::class);
    $this->assertOutcome = function (string $caseId, array $base, int $generation, int $position, array $extra = []): void {
        $expected = $this->caseById[$caseId]['expected'];
        $reopened = $this->actingAs($this->reader)->getJson($this->contentUrl)->assertOk()->json('data');
        $blocks = $reopened['content']['content'];
        expect(array_column(array_column($blocks, 'attrs'), 'blockId'))->toBe(['p42', 'p71'])
            ->and(implode('', array_column($blocks[0]['content'], 'text')))->toBe($expected['target_text'])
            ->and($blocks[1]['content'][0]['text'])->toBe($expected['neighbor_text'] ?? $this->pilot['seed']['content'][1]['content'][0]['text'])
            ->and(array_values(array_filter(array_column($blocks[0]['content'], 'marks'))))->toBe([
                array_map(fn (string $mark): array => ['type' => $mark], $expected['target_marks'] ?? ['bold']),
            ])
            ->and($reopened['collab_epoch'])->toBe($generation)
            ->and($reopened['state_version'])->toBe($position);
        $receipts = $this->owner->table('v_ai_text_commands')->whereNotNull('receipt_id')->count();
        $edits = $this->owner->table('v_outbox')->where('type', 'office.text_command_committed')->count();
        expect($receipts)->toBe($expected['receipts'] ?? 0)
            ->and($this->owner->table('v_ai_text_command_evidence')->count())->toBe($receipts)
            ->and($edits)->toBe($expected['logical_agent_edits']);

        if (($path = getenv('VAULTER_PILOT_CONTRACT_EVIDENCE')) !== false) {
            file_put_contents($path, json_encode([
                'case' => $caseId,
                'base' => $base,
                'generation' => $reopened['collab_epoch'],
                'position' => $reopened['state_version'],
                'receipts' => $receipts,
                'logical_agent_edits' => $edits,
            ] + $extra, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
        }
    };
});

test('pilot snapshot prepare requires a complete target block', function (): void {
    $read = $this->pilot['requests']['read'];
    $read['input']['selector'] = ['kind' => 'text_outline'];
    $read['input']['limit'] = 1;
    $outline = ($this->read)($read);
    expect($outline['truncated'])->toBeTrue()
        ->and($outline['data']['kind'])->toBe('text_outline');

    $prepare = $this->pilot['requests']['prepare'];
    $prepare['input']['read_token'] = $outline['read_token'];
    $rejected = ($this->sdk)($prepare);
    expect($rejected['ok'])->toBeFalse()
        ->and($rejected['error']['code'])->toBe('precondition_failed')
        ->and($this->office->query('ai_proposals')->count())->toBe(0);
    ($this->prepare)();
});

test('pilot snapshot rechecks block identity after a human PUT', function (string $caseId): void {
    $case = $this->caseById[$caseId];
    $proposal = ($this->prepare)();
    $before = $proposal['base'];
    $human = ($this->humanEdit)($case['human_edit'])->json('data');
    expect($human['collab_epoch'])->toBe($before['generation'])
        ->and($human['state_version'])->toBe($before['position'] + 1);

    ($this->decide)($proposal, ['digest' => str_repeat('0', 64)])
        ->assertStatus(409)->assertJsonPath('error.code', 'precondition_failed');
    Bus::assertNotDispatched(DispatchApprovedCommand::class);
    if ($caseId === 'same_target') {
        ($this->decide)($proposal)->assertStatus(409)->assertJsonPath('error.code', 'precondition_failed');
        Bus::assertNotDispatched(DispatchApprovedCommand::class);

        return;
    }
    ($this->decide)($proposal)->assertOk()->assertJsonPath('data.won', true);
    ($this->runDispatch)($proposal['proposal_id']);
    $execution = ($this->card)($proposal['proposal_id'])->assertOk()->json('data.execution');
    $status = ($this->status)($execution['command_id']);
    expect($status['ok'])->toBeTrue()
        ->and($status['result']['state'])->toBe($case['expected']['status'])
        ->and($execution['owner_status'])->toBe($status['result']['state'])
        ->and($this->office->query('ai_dispatches')->count())->toBe(1);

    if ($caseId === 'neighbor') {
        expect($execution['receipt_id'])->toBe($status['result']['receipt_id'])
            ->and($status['result']['marker'])->toBe(['generation' => $before['generation'], 'position' => $human['state_version'] + 1]);
        ($this->verifyReceipt)($status['result']);
        $conflict = ($this->sdk)([
            'version' => 1,
            'operation' => OfficeOperation::Commit->value,
            'input' => ['proposal_id' => $proposal['proposal_id'], 'digest' => $proposal['digest'], 'command_id' => 'another-command'],
        ]);
        expect($conflict['ok'])->toBeFalse()->and($conflict['error']['code'])->toBe('idempotency_conflict');
    } else {
        expect($status['result']['reason'])->toBe($case['expected']['reason'])
            ->and($status['result'])->not->toHaveKey('receipt_id')
            ->and($execution['rejection_reason'])->toBe($case['expected']['reason']);
        $commit = ($this->sdk)([
            'version' => 1,
            'operation' => OfficeOperation::Commit->value,
            'input' => ['proposal_id' => $proposal['proposal_id'], 'digest' => $proposal['digest'], 'command_id' => $execution['command_id']],
        ]);
        expect($commit['ok'])->toBeFalse()->and($commit['error']['code'])->toBe($case['expected']['reason']);
    }

    ($this->assertOutcome)($caseId, $before, $before['generation'], $human['state_version'] + $case['expected']['logical_agent_edits'], [
        'status' => $status['result']['state'],
        'reason' => $status['result']['reason'] ?? null,
        'receipt_sha256' => isset($execution['receipt_id']) ? hash('sha256', $execution['receipt_id']) : null,
        'at_commit' => $case['expected']['at_commit'] ?? null,
        'utf16' => $this->pilot['target_selector'],
    ]);
})->with(['neighbor', 'same_target']);

test('pilot snapshot recovers the same receipt after response loss and worker interruption', function (): void {
    $proposal = ($this->prepare)();
    $id = $proposal['proposal_id'];
    $before = $proposal['base'];
    ($this->decide)($proposal)->assertOk(); // Discard the first POST body.
    $dispatch = $this->office->query('ai_dispatches')->where('proposal_id', $id);
    $event = $dispatch->value('event_id');

    // Commit calls this port after the owner transaction and before settling the route and dispatch.
    $this->mock(ProposalSuggestionPort::class)
        ->shouldReceive('onProposalCommitted')->once()->ordered()->andThrow(new RuntimeException('pilot worker interrupted'))
        ->shouldReceive('onProposalCommitted')->once()->ordered()->andReturnNull();
    $this->app->forgetInstance(Commit::class);
    expect(fn () => ($this->runDispatch)($id))->toThrow(RuntimeException::class, 'pilot worker interrupted');
    $receipt = $this->owner->table('v_ai_text_commands')->value('receipt_id');
    expect($receipt)->toBeUuid()
        ->and($dispatch->value('state'))->toBe('ready')
        ->and($this->office->query('ai_owner_routes')->value('receipt_id'))->toBeNull()
        ->and($this->owner->transactionLevel())->toBe(0)
        ->and($this->fixture->snapshot()->stateVersion)->toBe($before['position'] + 1);

    $retry = ($this->decide)($proposal)->assertOk()->assertJsonPath('data.won', false)->json('data.proposal.execution');
    expect($retry['receipt_id'])->toBe($receipt);
    ($this->runDispatch)($id, 1);
    $execution = ($this->card)($id)->assertOk()->json('data.execution');
    expect($execution['receipt_id'])->toBe($receipt)
        ->and($execution['command_id'])->toBe($retry['command_id'])
        ->and($dispatch->pluck('event_id')->all())->toBe([$event])
        ->and($dispatch->value('state'))->toBe('delivered')
        ->and($dispatch->value('attempts'))->toBe(2);
    $status = ($this->status)($execution['command_id']);
    expect($status['ok'])->toBeTrue()
        ->and($status['result']['state'])->toBe($this->caseById['lost_response']['expected']['status'])
        ->and($status['result']['receipt_id'])->toBe($receipt);
    ($this->verifyReceipt)($status['result']);
    ($this->assertOutcome)('lost_response', $before, $before['generation'], $before['position'] + 1, [
        'status' => $status['result']['state'],
        'receipt_sha256' => hash('sha256', $receipt),
        'attempts' => $dispatch->value('attempts'),
        'durable_dispatches' => $dispatch->count(),
    ]);
});

test('pilot snapshot restore fences off an approved command from the old generation', function (): void {
    $initial = $this->fixture->snapshot();
    $proposal = ($this->prepare)();
    ($this->decide)($proposal)->assertOk()->assertJsonPath('data.won', true);
    $head = $this->actingAs($this->reviewer)->getJson($this->contentUrl)->assertOk();
    $restoreUrl = dirname($this->contentUrl).'/revisions/'.$initial->headRevisionId.'/restore';
    $restored = $this->postJson($restoreUrl, [], [
        'If-Match' => $head->headers->get('ETag'), 'Idempotency-Key' => 'pilot-restore-1',
    ])->assertOk()->json('data');
    expect($restored['collab_epoch'])->toBe($initial->epoch + 1)
        ->and($restored['state_version'])->toBe($initial->stateVersion + 1);

    ($this->runDispatch)($proposal['proposal_id']);
    $execution = ($this->card)($proposal['proposal_id'])->assertOk()->json('data.execution');
    $status = ($this->status)($execution['command_id']);
    $expected = $this->caseById['restore']['expected'];
    expect($status['ok'])->toBeTrue()
        ->and($status['result']['state'])->toBe($expected['status'])
        ->and($status['result']['reason'])->toBe($expected['reason'])
        ->and($execution['receipt_id'])->toBeNull();
    ($this->assertOutcome)('restore', $proposal['base'], $restored['collab_epoch'], $restored['state_version'], [
        'status' => $status['result']['state'], 'reason' => $status['result']['reason'],
    ]);
});

test('pilot snapshot denies a human decision when a participant has lost access', function (string $revoked): void {
    $proposal = ($this->prepare)();
    $before = $proposal['base'];
    if ($revoked === 'initiator') {
        $this->fixture->revoke();
    } else {
        $this->fixture->drive->access()->revoke($this->fixture->drive->root()->id, $this->reviewerGrant->id);
    }

    $case = $this->caseById['revoked'];
    $variant = array_column($case['variants'], null, 'revoked')[$revoked];
    ($this->decide)($proposal)->assertNotFound()->assertJsonPath('error.code', $variant['code']);
    if ($revoked === 'initiator') {
        $status = ($this->status)($this->pilot['requests']['human_decision_body']['command_id']);
        expect($status['ok'])->toBeFalse()->and($status['error']['code'])->toBe($variant['code']);
    } else {
        ($this->card)($proposal['proposal_id'])->assertOk()
            ->assertJsonPath('data.approval.decision', $variant['initiator_proposal'])
            ->assertJsonPath('data.execution.command_id', null);
    }
    Bus::assertNotDispatched(DispatchApprovedCommand::class);
    expect($this->office->query('ai_owner_routes')->count())->toBe(0)
        ->and($this->office->query('ai_dispatches')->count())->toBe(0);
    ($this->assertOutcome)('revoked', $before, $before['generation'], $before['position'], [
        'revoked' => $revoked, 'reason' => $variant['code'],
    ]);
})->with(['initiator', 'reviewer']);

test('pilot snapshot rejects stale and unguarded full document PUTs without losing the saved neighbor', function (): void {
    $head = $this->actingAs($this->fixture->actor)->getJson($this->contentUrl)->assertOk();
    $stale = $head->headers->get('ETag');
    $before = ['generation' => $head->json('data.collab_epoch'), 'position' => $head->json('data.state_version')];
    expect($stale)->toBeString()->toStartWith('"');
    $draft = $head->json('data.content');
    $draft['content'][0]['content'][1]['text'] = '26';

    $saved = ($this->humanEdit)($this->caseById['neighbor']['human_edit']);
    $newTag = $saved->headers->get('ETag');
    expect($newTag)->toBeString()->not->toBe($stale);
    $this->actingAs($this->reader)->putJson($this->contentUrl, ['content' => $draft], ['If-Match' => $stale])
        ->assertForbidden()->assertJsonPath('code', 'permission_denied');
    $this->actingAs($this->fixture->actor);
    $this->putJson($this->contentUrl, ['content' => $draft])->assertStatus(428)->assertJsonPath('code', 'precondition_required');
    $refused = $this->putJson($this->contentUrl, ['content' => $draft], ['If-Match' => $stale])
        ->assertStatus($this->caseById['stale_rest']['expected']['http_status'])->assertJsonPath('code', 'document_state_mismatch');
    $this->getJson($this->contentUrl)->assertOk()->assertHeader('ETag', $newTag);
    ($this->assertOutcome)('stale_rest', $before, $before['generation'], $before['position'] + 1, [
        'http_status' => $refused->status(), 'code' => $refused->json('code'), 'missing_if_match' => 428,
    ]);
});

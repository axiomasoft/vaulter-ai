<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

function bindInitiatorResolver(object $test, CallContext $initiator): void
{
    app()->instance(ApprovedCommandContextResolver::class, new class($initiator) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $initiator) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $this->initiator->tenantId === $tenantId ? $this->initiator : null;
        }
    });
}

test('decideProposal wins once, executes once, and rejects a different command_id after approval', function (): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $reviewer = TestActor::query()->create(['name' => 'Reviewer', 'email' => 'p43-rev@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($reviewer), RoleRegistry::WRITER));
    $reviewerCtx = new CallContext('61', 'default', 'user/'.$reviewer->getKey(), driveId: $fixture->context->driveId, actor: $reviewer);
    bindInitiatorResolver($this, $fixture->context);

    $proposal = $fixture->prepare();

    // Before decision: SDK commit returns approval_required and writes nothing.
    expect($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal, 'edit-before'))->errorCode)
        ->toBe(ErrorCode::ApprovalRequired);

    /** @var OfficeWorkspaceService $workspace */
    $workspace = $this->app->make(OfficeWorkspaceService::class);

    // 64 zeros digest fails with precondition_failed without mutating state.
    expect(fn () => $workspace->decideProposal($reviewerCtx, $proposal->proposal_id, str_repeat('0', 64), true, 'edit-17'))
        ->toThrow(OfficeException::class);

    $first = $workspace->decideProposal($reviewerCtx, $proposal->proposal_id, $proposal->digest, true, 'edit-17');
    $again = $workspace->decideProposal($reviewerCtx, $proposal->proposal_id, $proposal->digest, true, 'edit-17');
    expect($first['won'])->toBeTrue()
        ->and($again['won'])->toBeFalse()
        ->and($again['proposal']['execution']['command_id'])->toBe('edit-17');
    Bus::assertDispatchedTimes(DispatchApprovedCommand::class, 2);

    // Run queued worker.
    $this->app->call([new DispatchApprovedCommand($fixture->context->tenantId, $proposal->proposal_id), 'handle']);

    $view = $workspace->showProposal($fixture->context, $proposal->proposal_id);
    expect($view['approval']['human_status'])->toBe('approved')
        ->and($view['execution']['owner_status'])->toBe('committed')
        ->and($view['execution']['receipt_id'])->toBeString()
        ->and(DB::table('v_ai_text_commands')->count())->toBe(1);

    // Sending a different command_id for the same proposal_id returns idempotency_conflict.
    $conflict = $fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal, 'edit-other'));
    expect($conflict->ok)->toBeFalse()
        ->and($conflict->errorCode)->toBe(ErrorCode::IdempotencyConflict)
        ->and(DB::table('v_ai_text_commands')->count())->toBe(1);
});

test('revoking initiator edit between approve and worker blocks execution while preserving view status', function (): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $reviewer = TestActor::query()->create(['name' => 'Reviewer2', 'email' => 'p43-rev2@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($reviewer), RoleRegistry::WRITER));
    $reviewerCtx = new CallContext('61', 'default', 'user/'.$reviewer->getKey(), driveId: $fixture->context->driveId, actor: $reviewer);
    bindInitiatorResolver($this, $fixture->context);

    $proposal = $fixture->prepare();
    $workspace = $this->app->make(OfficeWorkspaceService::class);
    $workspace->decideProposal($reviewerCtx, $proposal->proposal_id, $proposal->digest, true, 'edit-revoked');

    // Downgrade initiator to reader before worker runs.
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::READER));

    $this->app->call([new DispatchApprovedCommand($fixture->context->tenantId, $proposal->proposal_id), 'handle']);

    $view = $workspace->showProposal($fixture->context, $proposal->proposal_id);
    expect($view['approval']['human_status'])->toBe('approved')
        ->and($view['execution']['owner_status'])->toBe('rejected')
        ->and(DB::table('v_ai_text_commands')->count())->toBe(0)
        ->and($fixture->snapshot()->stateVersion)->toBe(1);
});

test('policy revision change before decision returns scope_changed and expiry/dedupe_until follow clock', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    Config::set('vaulter-ai.profiles.strict_rev', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1'],
        'revision' => 'H41',
        'require_host_revision' => true,
    ]);
    $h41Ctx = new CallContext('61', 'default', $fixture->context->effectiveSubject, 'strict_rev', 'H41', $fixture->context->driveId, $fixture->context->actor);
    $office = $this->app->make(\Vaulter\Ai\Core\Contracts\Office::class);
    $read = $office->handle($h41Ctx, new \Vaulter\Ai\Core\Data\OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => $fixture->node->id,
        'selector' => (object) ['kind' => 'text_block', 'block_id' => 'p42'],
    ]));
    $prep = $office->handle($h41Ctx, new \Vaulter\Ai\Core\Data\OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => $fixture->node->id,
        'command' => 'text.replace_exact@1',
        'read_token' => $read->result->read_token,
        'arguments' => (object) ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ]));
    expect($prep->ok)->toBeTrue();

    // Advance host policy revision H41 -> H42 before decision.
    Config::set('vaulter-ai.profiles.strict_rev.revision', 'H42');
    $h42Ctx = new CallContext('61', 'default', $fixture->context->effectiveSubject, 'strict_rev', 'H42', $fixture->context->driveId, $fixture->context->actor);
    bindInitiatorResolver($this, $h42Ctx);

    $workspace = $this->app->make(OfficeWorkspaceService::class);
    try {
        $workspace->decideProposal($h42Ctx, $prep->result->proposal_id, $prep->result->digest, true, 'edit-h42');
        $this->fail('Expected scope_changed.');
    } catch (OfficeException $e) {
        expect($e->errorCode)->toBe(ErrorCode::ScopeChanged);
    }

    expect(DB::table('v_ai_owner_routes')->count())->toBe(0)
        ->and(DB::table('v_ai_dispatches')->count())->toBe(0);

    // Expiry check with clock shift.
    bindInitiatorResolver($this, $fixture->context);
    $proposal2 = $fixture->prepare();
    $this->fixedClock->advanceSeconds(7200);
    try {
        $workspace->decideProposal($fixture->context, $proposal2->proposal_id, $proposal2->digest, true, 'edit-exp');
        $this->fail('Expected proposal_expired.');
    } catch (OfficeException $e) {
        expect($e->errorCode)->toBe(ErrorCode::ProposalExpired);
    }
});

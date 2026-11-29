<?php

declare(strict_types=1);

use App\Models\StandActor;
use App\Providers\StandServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Vaulter\Ai\Core\Actions\ResolveProposal;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\RunContextResolver;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\NextAction;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\ReadTokens;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Schema\OfficeCoreSchema;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Sheets\Writing\SheetCommandOwner;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

beforeEach(function (): void {
    Config::set('vaulter-ai.profiles.office-pilot.revision', 'P3');
});

function revisionContext(TextCommandFixture $fixture, string $revision, array $attributes = [], string $profile = 'office-pilot'): CallContext
{
    return new CallContext(
        $fixture->context->tenantId, $fixture->context->projectScope, $fixture->context->effectiveSubject,
        $profile, $revision, $fixture->context->driveId, $fixture->actor, $attributes,
    );
}

function revisionRead(TextCommandFixture $fixture, CallContext $context): string
{
    $read = $fixture->call(OfficeOperation::Read, ['selector' => (object) ['kind' => 'text_block', 'block_id' => 'p42']], $context);
    expect($read->ok)->toBeTrue();

    return $read->result->read_token;
}

function revisionPrepare(TextCommandFixture $fixture, CallContext $context, string $token): OfficeResponse
{
    return $fixture->call(OfficeOperation::Prepare, [
        'command' => 'text.replace_exact@1',
        'read_token' => $token,
        'arguments' => (object) ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ], $context);
}

function revisionError(OfficeResponse $response, ErrorCode $code, NextAction $next): void
{
    expect($response->errorCode)->toBe($code)->and($response->nextAction)->toBe($next);
}

function revisionCounts(TextCommandFixture $fixture): array
{
    $db = app(OfficeDatabase::class);

    return [
        $db->query('ai_read_tokens')->count(), $db->query('ai_proposals')->count(),
        $db->query('ai_owner_routes')->count(), $db->query('ai_dispatches')->count(),
        $db->query('ai_run_steps')->count(), $fixture->snapshot()->stateVersion,
    ];
}

function revisionReviewer(TextCommandFixture $fixture, bool $canApprove): CallContext
{
    $actor = TestActor::query()->create(['name' => 'Reviewer', 'email' => 'revision-reviewer@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));

    return new CallContext(
        $fixture->context->tenantId, $fixture->context->projectScope, 'user/'.$actor->getKey(),
        'office-pilot', 'reviewer-revision', $fixture->context->driveId, $actor, ['can_approve' => $canApprove],
    );
}

function revisionInitiatorResolver(?CallContext $context): ApprovedCommandContextResolver
{
    $resolver = new class($context) implements ApprovedCommandContextResolver
    {
        public array $calls = [];

        public function __construct(public ?CallContext $current) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            $this->calls[] = [$tenantId, $proposalId];

            return $this->current;
        }
    };
    app()->instance(ApprovedCommandContextResolver::class, $resolver);

    return $resolver;
}

function revisionDowngrade(TextCommandFixture $fixture): void
{
    $fixture->revoke();
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::READER));
}

test('strict host H41 and profile P3 are stored independently and H42 needs a new read and proposal', function (): void {
    Config::set('vaulter-ai.profiles.office-pilot.approval', 'automatic');
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $h42 = revisionContext($fixture, 'H42');
    $token = revisionRead($fixture, $h41);
    $proposal = revisionPrepare($fixture, $h41, $token)->result;
    $stored = app(Proposals::class)->find($h41, $fixture->node->id, $proposal->proposal_id);
    expect(app(ReadTokens::class)->verify($h41, $token, $fixture->node->id)->hostPolicyRevision)->toBe('H41')
        ->and($stored->hostPolicyRevision)->toBe('H41')->and($stored->policyRevision)->toBe('P3')
        ->and((new DateTimeImmutable($stored->plan->expiresAt))->getTimestamp() - $stored->createdAt->getTimestamp())->toBe(3600);

    $before = revisionCounts($fixture);
    revisionError(revisionPrepare($fixture, $h42, $token), ErrorCode::ScopeChanged, NextAction::Reread);
    revisionError($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), $h42), ErrorCode::ScopeChanged, NextAction::Reread);
    $runs = app(Runs::class);
    $run = $runs->createOrFind($h42, 'agentools', 'strict-revision', 'P3', []);
    $commit = app(StepCommitCoordinator::class)->executeOrResume($h42, $run->runId, $fixture->node->id, $proposal->proposal_id, $proposal->digest);
    revisionError($commit['response'], ErrorCode::ScopeChanged, NextAction::Reread);
    expect($commit['step'])->toBeNull()->and(revisionCounts($fixture))->toBe($before);

    $fresh = revisionPrepare($fixture, $h42, revisionRead($fixture, $h42));
    expect($fresh->ok)->toBeTrue()->and($fresh->result->digest)->not->toBe($proposal->digest)
        ->and($fixture->call(OfficeOperation::Commit, $fixture->commitInput($fresh->result), $h42)->ok)->toBeTrue();
});

test('changing only the profile revision or approval still requires a new proposal', function (string $key, string $value): void {
    Config::set('vaulter-ai.profiles.office-pilot.approval', 'automatic');
    $fixture = new TextCommandFixture($this->app);
    $context = revisionContext($fixture, 'H41');
    $proposal = revisionPrepare($fixture, $context, revisionRead($fixture, $context))->result;
    $before = revisionCounts($fixture);
    Config::set("vaulter-ai.profiles.office-pilot.{$key}", $value);

    revisionError($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), $context), ErrorCode::PreconditionFailed, NextAction::Reread);
    expect(revisionCounts($fixture))->toBe($before);
})->with([['revision', 'P4'], ['approval', 'human']]);

test('strict records without a usable saved H fail closed and legacy records still work', function (?string $saved): void {
    Config::set('vaulter-ai.profiles.office-pilot.approval', 'automatic');
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $token = revisionRead($fixture, $h41);
    $proposal = revisionPrepare($fixture, $h41, $token)->result;
    $db = app(OfficeDatabase::class);
    $db->query('ai_read_tokens')->update(['host_policy_revision' => $saved]);
    $db->query('ai_proposals')->update(['host_policy_revision' => $saved]);

    $before = revisionCounts($fixture);
    revisionError(revisionPrepare($fixture, $h41, $token), ErrorCode::ScopeChanged, NextAction::Reread);
    revisionError($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), $h41), ErrorCode::ScopeChanged, NextAction::Reread);
    expect(revisionCounts($fixture))->toBe($before);

    Config::set('vaulter-ai.profiles.documents.revision', 'P3');
    $legacy = revisionContext($fixture, 'H42', profile: 'documents');
    expect(revisionPrepare($fixture, $legacy, $token)->ok)->toBeTrue()
        ->and($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), $legacy)->ok)->toBeTrue();
})->with([null, '']);

test('under the proposal lock the current initiator and clock decide whether pending can change', function (string $change, ErrorCode $code, NextAction $next): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $token = revisionRead($fixture, $h41);
    $proposal = revisionPrepare($fixture, $h41, $token)->result;
    $reviewer = revisionReviewer($fixture, true);
    $host = revisionInitiatorResolver($h41);
    $resolver = app(ResolveProposal::class);
    $db = app(OfficeDatabase::class);
    $before = revisionCounts($fixture);

    $changed = false;
    $db->connection()->beforeExecuting(function (string $sql) use (&$changed, $change, $fixture, $host): void {
        if ($changed || ! str_starts_with($sql, 'select * from "v_ai_proposals"') || ! str_contains($sql, '"effective_subject"')) {
            return;
        }
        $changed = true;
        if ($change === 'expiry') {
            $this->fixedClock->advanceSeconds(3601);
        } else {
            $host->current = revisionContext($fixture, 'H42');
        }
    });
    if ($change === 'edit') {
        revisionDowngrade($fixture);
        revisionError($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), revisionContext($fixture, 'H42')), $code, $next);
        revisionError(revisionPrepare($fixture, revisionContext($fixture, 'H42'), $token), $code, $next);
    }

    $scope = new CommandScope($h41, $fixture->node->id, 'decision-1');
    expect(fn () => $resolver->resolve($scope, $proposal->proposal_id, $proposal->digest, $reviewer, true))
        ->toThrow(function (OfficeException $failure) use ($code, $next): void {
            revisionError(app(WireErrorMapper::class)->toResponse(OfficeOperation::Commit, $failure->errorCode), $code, $next);
        });
    expect($changed)->toBeTrue()
        ->and($host->calls)->toBe([[$h41->tenantId, $proposal->proposal_id]])
        ->and($db->query('ai_proposals')->value('decision'))->toBe('pending')
        ->and(revisionCounts($fixture))->toBe($before);
    Bus::assertNothingDispatched();
})->with([
    'host revision' => ['host', ErrorCode::ScopeChanged, NextAction::Reread],
    'expires before CAS' => ['expiry', ErrorCode::ProposalExpired, NextAction::Reread],
    'revoked edit hides H' => ['edit', ErrorCode::ResourceUnavailable, NextAction::Stop],
]);

test('workspace separates review from initiate permission and re-resolves the initiator for a new decision', function (): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $proposal = revisionPrepare($fixture, $h41, revisionRead($fixture, $h41))->result;
    $host = revisionInitiatorResolver($h41);
    $reviewer = revisionReviewer($fixture, false);
    $resolver = new class($reviewer) implements CallContextResolver
    {
        public function __construct(public CallContext $current) {}

        public function resolve(Request $request): ?CallContext
        {
            return $this->current;
        }
    };
    $this->app->instance(CallContextResolver::class, $resolver);
    $path = '/office/proposals/'.$proposal->proposal_id;
    $body = ['digest' => $proposal->digest, 'approved' => true];
    $before = revisionCounts($fixture);
    $this->getJson($path)->assertOk();
    $host->calls = [];
    $this->postJson($path.'/decision', $body)->assertNotFound()
        ->assertJsonPath('error.code', 'resource_unavailable')->assertJsonPath('error.next_action', 'stop');
    expect($host->calls)->toBe([])->and(revisionCounts($fixture))->toBe($before);

    $resolver->current = new CallContext(
        $reviewer->tenantId, $reviewer->projectScope, $reviewer->effectiveSubject,
        $reviewer->profile, $reviewer->policyRevision, $reviewer->driveId, $reviewer->actor, ['can_approve' => true],
    );
    $this->postJson($path.'/decision', $body)->assertOk()->assertJsonPath('data.won', true);
    expect($host->calls)->toBe(array_fill(0, 3, [$h41->tenantId, $proposal->proposal_id]));
    Bus::assertDispatchedTimes(DispatchApprovedCommand::class, 1);
});

test('a strict decision fails closed if the resolver gives no context or a foreign initiator', function (?array $identity): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $proposal = revisionPrepare($fixture, $h41, revisionRead($fixture, $h41))->result;
    $foreign = $identity === null ? null : new CallContext(
        $identity[0] ?? $h41->tenantId, $identity[1] ?? $h41->projectScope, $identity[2] ?? $h41->effectiveSubject,
        'office-pilot', 'H41', $h41->driveId, $h41->actor,
    );
    revisionInitiatorResolver($foreign);
    $before = revisionCounts($fixture);
    $scope = new CommandScope($h41, $fixture->node->id, 'decision-1');
    expect(fn () => app(ResolveProposal::class)->resolve($scope, $proposal->proposal_id, $proposal->digest, $h41, true))
        ->toThrow(OfficeException::class, 'Resource is unavailable.');
    expect(revisionCounts($fixture))->toBe($before);
    Bus::assertNothingDispatched();
})->with([null, [['foreign', null, null]], [[null, 'foreign', null]], [[null, null, 'user/foreign']]]);

test('HTTP resolves live authentication on every request and preserves the body boundary', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $http = new class(revisionContext($fixture, 'H41')) implements CallContextResolver
    {
        public int $calls = 0;

        public function __construct(public ?CallContext $current) {}

        public function resolve(Request $request): ?CallContext
        {
            $this->calls++;

            return $this->current;
        }
    };
    $this->app->instance(CallContextResolver::class, $http);
    $path = '/api/vaulter-ai/v1/operations';
    $read = ['version' => 1, 'operation' => 'office.read', 'input' => [
        'resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
    ]];
    $this->postJson($path, $read)->assertOk()->assertJsonPath('ok', true);
    $before = revisionCounts($fixture);
    $http->current = null;
    $this->postJson($path, $read)->assertUnauthorized()
        ->assertJsonPath('error.code', 'authentication_required')->assertJsonPath('error.next_action', 'stop');
    $json = json_encode($read, JSON_THROW_ON_ERROR);
    $this->call('POST', $path, server: ['CONTENT_TYPE' => 'application/json'], content: str_pad($json, 1_048_577))
        ->assertStatus(413)->assertExactJson(['error' => 'request_too_large']);
    expect($http->calls)->toBe(2)->and(revisionCounts($fixture))->toBe($before);

    $http->current = revisionContext($fixture, 'H42');
    $this->call('POST', $path, server: ['CONTENT_TYPE' => 'application/json'], content: str_pad($json, 1_048_576))
        ->assertOk()->assertJsonPath('ok', true);
});

test('pending commit keeps the same Office error for humans and subagents', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $proposal = revisionPrepare($fixture, $h41, revisionRead($fixture, $h41))->result;
    $http = new class($h41) implements CallContextResolver
    {
        public function __construct(public CallContext $current) {}

        public function resolve(Request $request): ?CallContext
        {
            return $this->current;
        }
    };
    $this->app->instance(CallContextResolver::class, $http);
    $body = ['version' => 1, 'operation' => 'office.commit', 'input' => ['resource_id' => $fixture->node->id] + $fixture->commitInput($proposal)];
    $before = revisionCounts($fixture);
    $this->postJson('/api/vaulter-ai/v1/operations', $body)->assertStatus(409)
        ->assertJsonPath('error.code', 'approval_required')->assertJsonPath('error.next_action', 'await_approval');
    $http->current = revisionContext($fixture, 'H41', ['office_subagent' => true]);
    $this->postJson('/api/vaulter-ai/v1/operations', $body)->assertForbidden()
        ->assertJsonPath('error.code', 'approval_required')->assertJsonPath('error.next_action', 'await_approval');
    expect(revisionCounts($fixture))->toBe($before);
});

test('dispatch refuses a new effect at H42 and recovers an accepted receipt after H42 with view only', function (bool $accepted): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $proposal = revisionPrepare($fixture, $h41, revisionRead($fixture, $h41))->result;
    $host = revisionInitiatorResolver($h41);
    $scope = new CommandScope($h41, $fixture->node->id, 'edit-1');
    if (! $accepted) {
        $run = app(Runs::class)->createOrFind($h41, 'agentools', 'stale-dispatch', 'P3', []);
        $pending = app(StepCommitCoordinator::class)->executeOrResume(
            $h41, $run->runId, $fixture->node->id, $proposal->proposal_id, $proposal->digest, 'edit-1',
        );
        revisionError($pending['response'], ErrorCode::ApprovalRequired, NextAction::AwaitApproval);
    }
    expect(app(ResolveProposal::class)->resolve($scope, $proposal->proposal_id, $proposal->digest, $h41, true))->toBeTrue();
    $job = new DispatchApprovedCommand($h41->tenantId, $proposal->proposal_id);
    $db = app(OfficeDatabase::class);

    if ($accepted) {
        $fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), $h41);
        $receipt = $db->query('ai_owner_routes')->value('receipt_id');
        expect($receipt)->toBeString();
        $db->query('ai_owner_routes')->update(['receipt_id' => null]);
        $this->fixedClock->advanceSeconds(3601);
        $h42 = revisionContext($fixture, 'H42');
        expect($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), $h42)->result->receipt_id)->toBe($receipt);
        $db->query('ai_owner_routes')->update(['receipt_id' => null]);
        expect(app(StepCommitCoordinator::class)->executeStandaloneCommit(
            $h42, $fixture->node->id, $proposal->proposal_id, $proposal->digest, 'edit-1',
        )->result->receipt_id)->toBe($receipt);
        $db->query('ai_owner_routes')->update(['receipt_id' => null]);
        revisionDowngrade($fixture);
        revisionError($fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal), $h42), ErrorCode::ResourceUnavailable, NextAction::Stop);
    }

    $before = revisionCounts($fixture);
    $host->current = revisionContext($fixture, 'H42');
    $this->app->call([$job, 'handle']);
    expect(revisionCounts($fixture))->toBe($before)
        ->and($db->query('ai_dispatches')->value('state'))->toBe($accepted ? 'delivered' : 'exhausted')
        ->and($db->query('ai_owner_routes')->value('receipt_id'))->toBe($receipt ?? null);
    if (! $accepted) {
        expect($db->query('ai_run_steps')->value('safe_error'))->toBe('scope_changed');
    }
})->with([false, true]);

test('the Sheets worker settles the accepted formula receipt with view only and Office can still verify it', function (): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new SheetCommandFixture($this->app);
    $h41 = new CallContext('61', 'default', $fixture->context->effectiveSubject, 'office-pilot', 'H41', $fixture->context->driveId, $fixture->actor);
    $resourceId = $fixture->node->id;
    $read = $fixture->call(OfficeOperation::Read, ['selector' => (object) [
        'kind' => 'sheet_table', 'sheet_id' => 'expenses', 'table_id' => 'costs',
        'columns' => ['plan', 'actual', 'delta'], 'row_ids' => ['r-telecom', 'r-travel'],
    ]], $h41);
    expect($read->ok)->toBeTrue();
    $prepared = $fixture->call(OfficeOperation::Prepare, [
        'command' => 'sheet.fill_formula@2', 'read_token' => $read->result->read_token,
        'arguments' => (object) [
            'sheet_id' => 'expenses', 'table_id' => 'costs', 'scope' => 'fixed_members',
            'destination_column_id' => 'delta', 'expression' => (object) [
                'op' => 'add', 'left_column_id' => 'plan', 'right_column_id' => 'actual',
            ],
        ],
    ], $h41);
    expect($prepared->ok)->toBeTrue();
    $proposal = $prepared->result;
    $host = revisionInitiatorResolver($h41);
    $scope = new CommandScope($h41, $resourceId, 'sheet-add-recovery');
    expect(app(ResolveProposal::class)->resolve($scope, $proposal->proposal_id, $proposal->digest, $h41, true))->toBeTrue();
    $routes = app(OwnerRoutes::class);
    $plan = app(Proposals::class)->find($h41, $resourceId, $proposal->proposal_id)->plan;

    // The real owner accepts the command, but Core never receives the response to settle its route.
    $before = $fixture->snapshot();
    $accepted = app(SheetCommandOwner::class)->commit($scope, $plan);
    expect($accepted->state)->toBe('committed')->and($accepted->receiptId)->toBeString()
        ->and($routes->find($scope)->receiptId)->toBeNull();
    $position = $fixture->snapshot()->stateVersion;
    expect($position)->toBe($before->stateVersion + 1);

    $readerGrant = $fixture->downgradeToReader();
    $this->fixedClock->advanceSeconds(3601);
    $h42 = new CallContext('61', 'default', $h41->effectiveSubject, $h41->profile, 'H42', $h41->driveId, $fixture->actor);
    $host->current = $h42;
    $directory = app(ResourceDirectory::class);
    expect($directory->findAccessible($h42, $resourceId, 'edit'))->toBeNull()
        ->and($directory->findAccessible($h42, $resourceId, 'view'))->not->toBeNull();
    $job = new DispatchApprovedCommand($h42->tenantId, $proposal->proposal_id);
    $this->app->call([$job, 'handle']);
    expect(app(OfficeDatabase::class)->query('ai_dispatches')->value('state'))->toBe('delivered')
        ->and($routes->find($scope)->receiptId)->toBe($accepted->receiptId);

    $statusInput = ['command_id' => $scope->commandId];
    $status = $fixture->call(OfficeOperation::Status, $statusInput, $h42);
    expect($status->ok)->toBeTrue()
        ->and($status->result->receipt_id)->toBe($accepted->receiptId)
        ->and($status->result->marker)->toEqual($accepted->marker->toStdClass());
    $verifyInput = ['receipt_id' => $accepted->receiptId, 'mode' => 'at_commit'];
    foreach (['at_commit', 'current'] as $mode) {
        $verified = $fixture->call(OfficeOperation::Verify, array_replace($verifyInput, ['mode' => $mode]), $h42);
        expect($verified->ok)->toBeTrue()->and($verified->result->outcome)->toBe('passed')
            ->and($verified->result->receipt_id)->toBe($accepted->receiptId);
    }
    expect($fixture->snapshot()->stateVersion)->toBe($position);

    $fixture->drive->access()->revoke($fixture->drive->root()->id, $readerGrant);
    revisionError($fixture->call(OfficeOperation::Status, $statusInput, $h42), ErrorCode::ResourceUnavailable, NextAction::Stop);
    revisionError($fixture->call(OfficeOperation::Verify, $verifyInput, $h42), ErrorCode::ResourceUnavailable, NextAction::Stop);
});

test('the stand restores the initiating actor with current membership, ACL and host revision', function (string $source): void {
    $stand = dirname(__DIR__, 3).'/tests/consumers/office/host';
    require_once $stand.'/app/Models/StandActor.php';
    require_once $stand.'/app/Providers/StandServiceProvider.php';
    (require $stand.'/database/migrations/2026_01_01_000001_create_stand_tables.php')->up();
    // The stand tables are outside the suite's migration lifecycle and can outlive a dataset case.
    DB::table('stand_tokens')->delete();
    DB::table('stand_run_contexts')->delete();
    (new StandServiceProvider($this->app))->register();

    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $actorId = $fixture->actor->getKey();
    $actor = StandActor::query()->findOrFail($actorId);
    $drive = $fixture->drive;
    $rootId = $drive->root()->id;
    $grant = $drive->access()->grant($rootId, new GrantInput(Subject::ofModel($actor), RoleRegistry::WRITER));
    $membership = [
        'tenant_id' => $h41->tenantId, 'project_scope' => $h41->projectScope, 'user_id' => $actorId,
        'drive_id' => $h41->driveId, 'profile' => $h41->profile,
    ];
    DB::table('stand_tokens')->insert($membership + ['token_hash' => str_repeat('a', 64), 'policy_revision' => 'H41']);

    if ($source === 'proposal') {
        $proposal = revisionPrepare($fixture, $h41, revisionRead($fixture, $h41));
        expect($proposal->ok)->toBeTrue();
        $id = $proposal->result->proposal_id;
        $resolver = app(ApprovedCommandContextResolver::class);
    } else {
        $id = app(Runs::class)->createOrFind($h41, 'agentools', 'stand-live-context', 'P3', [])->runId;
        if ($source === 'stand-run') {
            DB::table('stand_run_contexts')->insert($membership + [
                'run_id' => $id, 'resource_id' => $fixture->node->id, 'policy_revision' => 'H41',
            ]);
        }
        $resolver = app(RunContextResolver::class);
    }

    $directory = app(ResourceDirectory::class);
    $initial = $resolver->resolve($h41->tenantId, $id);
    expect($initial?->policyRevision)->toBe('H41')
        ->and($directory->findAccessible($initial, $fixture->node->id, 'edit'))->not->toBeNull();

    $drive->access()->revoke($rootId, $grant->id);
    $drive->access()->grant($rootId, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));
    $liveMembership = DB::table('stand_tokens')->where('token_hash', str_repeat('a', 64));
    $liveMembership->update(['policy_revision' => 'H42']);
    $current = $resolver->resolve($h41->tenantId, $id);
    expect($current?->tenantId)->toBe($h41->tenantId)
        ->and($current?->projectScope)->toBe($h41->projectScope)
        ->and($current?->effectiveSubject)->toBe($h41->effectiveSubject)
        ->and($current?->actor)->toBeInstanceOf(StandActor::class)
        ->and($current?->actor->getKey())->toBe($actorId)
        ->and($current?->profile)->toBe('office-pilot')
        ->and($current?->driveId)->toBe($h41->driveId)
        ->and($current?->policyRevision)->toBe('H42')
        ->and($directory->findAccessible($current, $fixture->node->id, 'view'))->not->toBeNull()
        ->and($directory->findAccessible($current, $fixture->node->id, 'edit'))->toBeNull();

    $liveMembership->update(['policy_revision' => '']);
    expect($resolver->resolve($h41->tenantId, $id))->toBeNull();
    $liveMembership->delete();
    DB::table('stand_tokens')->insert(array_replace($membership, [
        'project_scope' => 'other', 'token_hash' => str_repeat('b', 64), 'policy_revision' => 'H99',
    ]));
    expect($resolver->resolve($h41->tenantId, $id))->toBeNull();
})->with(['stand snapshot' => 'stand-run', 'core run' => 'run', 'approval' => 'proposal']);

test('dispatch rechecks the host approval policy before its first effect', function (): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app);
    $approval = $this->mock(ProposalApprovalPolicy::class);
    $approval->shouldReceive('canApprove')->once()->andReturn(true);
    $approval->shouldReceive('isApprovalStillValidForCommit')->once()->andReturn(false);
    $h41 = revisionContext($fixture, 'H41');
    $proposal = revisionPrepare($fixture, $h41, revisionRead($fixture, $h41))->result;
    $host = revisionInitiatorResolver($h41);
    $scope = new CommandScope($h41, $fixture->node->id, 'approval-revoked');
    expect(app(ResolveProposal::class)->resolve($scope, $proposal->proposal_id, $proposal->digest, $h41, true))->toBeTrue();
    $db = app(OfficeDatabase::class);
    $before = revisionCounts($fixture);
    $this->app->call([new DispatchApprovedCommand($h41->tenantId, $proposal->proposal_id), 'handle']);
    expect(revisionCounts($fixture))->toBe($before)
        ->and($host->calls)->toBe(array_fill(0, 2, [$h41->tenantId, $proposal->proposal_id]))
        ->and($db->query('ai_dispatches')->value('state'))->toBe('exhausted')
        ->and($db->query('ai_owner_routes')->value('receipt_id'))->toBeNull();
});

test('the additive migration upgrades P3 on the configured connection and prefix without updating old rows', function (): void {
    $db = app(OfficeDatabase::class);
    if ($db->driver() !== 'sqlite') {
        $this->markTestSkipped('Uses a second in-memory SQLite connection.');
    }
    Config::set('database.connections.revision_test', [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fixture_', 'foreign_key_constraints' => true,
    ]);
    Config::set('vaulter-ai.database.connection', 'revision_test');
    Config::set('vaulter-ai.database.table_prefix', 'pilot_');
    $db = app(OfficeDatabase::class);
    $schema = app(OfficeCoreSchema::class);
    $migration = require __DIR__.'/../database/migrations/0001_01_01_000708_add_office_host_policy_revision.php';
    $schema->createAll();
    $schema->allowRangeTokens();
    $fixture = new TextCommandFixture($this->app);
    $h41 = revisionContext($fixture, 'H41');
    $migration->up();
    $token = revisionRead($fixture, $h41);
    $proposal = revisionPrepare($fixture, $h41, $token)->result;
    $migration->down();

    $conn = $db->connection();
    $oldColumns = $conn->getSchemaBuilder()->getColumnListing($db->table('ai_read_tokens'));
    $oldToken = $db->query('ai_read_tokens')->first($oldColumns);
    $oldProposal = $db->query('ai_proposals')->first(['proposal_id', 'policy_revision', 'digest']);
    $conn->enableQueryLog();
    $migration->up();
    $migration->up();
    $statements = array_column($conn->getQueryLog(), 'query');
    expect($migration->getConnection())->toBe('revision_test')
        ->and(array_values(preg_grep('/^alter table/i', $statements)))->toBe([
            'alter table "fixture_pilot_ai_read_tokens" add column "host_policy_revision" text',
            'alter table "fixture_pilot_ai_proposals" add column "host_policy_revision" text',
        ])
        ->and(preg_grep('/^update/i', $statements))->toBe([])
        ->and($db->query('ai_read_tokens')->first($oldColumns))->toEqual($oldToken)
        ->and($db->query('ai_proposals')->first(['proposal_id', 'policy_revision', 'digest']))->toEqual($oldProposal)
        ->and(app(ReadTokens::class)->verify($h41, $token, $fixture->node->id)->hostPolicyRevision)->toBeNull()
        ->and(app(Proposals::class)->find($h41, $fixture->node->id, $proposal->proposal_id)->hostPolicyRevision)->toBeNull();
});

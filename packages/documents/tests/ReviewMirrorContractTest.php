<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Vaulter\Ai\Collaboration\Tests\Support\LiveJournalTestCase;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\ProposalSuggestionPort;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Persistence\ApprovedDispatches;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Suggestions\OfficeReviewNotifications;
use Vaulter\Ai\Documents\Suggestions\ProposalSuggestionBridge;
use Vaulter\Ai\Documents\Suggestions\ReviewReconciler;
use Vaulter\Ai\Documents\Writing\SingleTextOwner;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Contracts\LegacyAttachResult;
use Vaulter\EditorPro\Review\Contracts\LegacyMirrorKey;
use Vaulter\EditorPro\Review\Contracts\LegacyMirrorPage;
use Vaulter\EditorPro\Review\Contracts\MirrorResult;
use Vaulter\EditorPro\Review\Contracts\OfficeMirrorState;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\EditorProReviewServiceProvider;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Tenancy\RestoreTenantContext;
use Vaulter\Testing\Tenancy\MutableTenantResolver;

if (! class_exists(EditorProReviewServiceProvider::class)) {
    // Develop against the real sibling packages, the same sources used by build-artifacts.php.
    $contracts = dirname(__DIR__, 4).'/vaulter-editor-pro/packages/contracts/src';
    $review = dirname(__DIR__, 4).'/vaulter-editor-pro/packages/review/src';
    if (! is_file($review.'/EditorProReviewServiceProvider.php')) {
        throw new RuntimeException('ReviewMirrorContractTest requires axiomasoft/vaulter-editor-pro-review.');
    }
    $loader = new ClassLoader;
    if (is_dir($contracts)) {
        $loader->addPsr4('Vaulter\\EditorPro\\Contracts\\', $contracts);
    }
    $loader->addPsr4('Vaulter\\EditorPro\\Review\\', $review);
    $loader->register(prepend: true);
}

class ReviewMirrorOfficeTestCase extends LiveJournalTestCase
{
    protected bool $verifyThroughHubHttp = false;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), EditorProReviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app->make(Repository::class);
        $config->set('vaulter-ai.database.table_prefix', 'office_');
        $config->set('vaulter.database.table_prefix', 'rv_');
        $config->set('vaulter.tenancy.enabled', true);
        $config->set('vaulter.tenancy.resolver', MutableTenantResolver::class);
        $config->set('vaulter-ai-documents.review_mirror.enabled', true);
        $app->singleton(MutableTenantResolver::class, static function (): MutableTenantResolver {
            $resolver = new MutableTenantResolver;
            $resolver->tenant = 61;

            return $resolver;
        });
    }
}

uses(ReviewMirrorOfficeTestCase::class);

beforeEach(function (): void {
    Bus::fake([DispatchApprovedCommand::class]);
    $this->fixture = new TextCommandFixture($this->app, automatic: false);
    $this->fixture->authorizeHttp();
    $this->db = app(OfficeDatabase::class);
    $this->port = app(ProposalMirrorPort::class);
    $this->reviewDb = app(ReviewLookup::class);
    $this->originalVersion = $this->fixture->snapshot()->stateVersion;
    app()->instance(ApprovedCommandContextResolver::class, new class($this->fixture->context) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $context) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $tenantId === $this->context->tenantId ? $this->context : null;
        }
    });
    app()->instance(ProposalVisibilityPolicy::class, new class implements ProposalVisibilityPolicy
    {
        public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool
        {
            return $viewer->actor->authorizable() !== null && $blockId === 'p42';
        }
    });
});

function observeReviewPort(ProposalMirrorPort $real, Closure $project, int $version = 1): ProposalMirrorPort
{
    return new class($real, $project, $version) implements ProposalMirrorPort
    {
        public function __construct(private ProposalMirrorPort $real, private Closure $callback, private int $version) {}

        public function contractVersion(): int
        {
            return $this->version;
        }

        public function project(OfficeMirrorState $event, ?DriveContext $editContext): MirrorResult
        {
            return ($this->callback)($event, $editContext);
        }

        public function scanLegacyProposals(string $tenantId, ?string $cursor, int $limit): LegacyMirrorPage
        {
            return $this->real->scanLegacyProposals($tenantId, $cursor, $limit);
        }

        public function attachLegacySuggestion(LegacyMirrorKey $key, OfficeMirrorState $authoritative): LegacyAttachResult
        {
            return $this->real->attachLegacySuggestion($key, $authoritative);
        }
    };
}

function commitMirrorOwner(TextCommandFixture $fixture, object $prepared): string
{
    $proposal = app(Proposals::class)->find($fixture->context, $fixture->node->id, $prepared->proposal_id);
    $route = app(OwnerRoutes::class)->boundForProposal($proposal);
    $result = app(SingleTextOwner::class)->commit(
        new CommandScope($fixture->context, $fixture->node->id, $route->route->commandId, $route->route->fingerprint),
        $proposal->plan,
    );
    expect($result->state)->toBe('committed');

    return $result->receiptId;
}

it('materializes a prefixed mirror and recovers the owner receipt after a crash and ACL revocation', function (bool $retryDispatch): void {
    $proposal = $this->fixture->prepare();
    $this->fixture->edit('p71', static fn (array $children): array => [['type' => 'text', 'text' => 'A neighbor changed.']]);
    $rows = $this->db->query(OfficeReviewNotifications::TABLE);
    expect($this->db->table(OfficeReviewNotifications::TABLE))->toBe('office_ai_review_projections')
        ->and($this->reviewDb->table('review_proposal_mirrors'))->toBe('rv_review_proposal_mirrors')
        ->and($rows->value('phase'))->toBe('prepared');
    $url = route('vaulter-ai.workspace.proposals.decide', ['id' => $proposal->proposal_id]);
    $headers = ['Authorization' => 'Bearer scenario-test-token', 'X-Vaulter-Decision-Replay' => 'strict-v1'];
    $show = route('vaulter-ai.workspace.proposals.show', ['id' => $proposal->proposal_id]);
    $this->getJson($show, $headers)->assertOk()->assertJsonPath('data.compatibility.state', 'compatible');
    $this->postJson($url, ['approved' => true, 'digest' => str_repeat('f', 64), 'command_id' => 'edit-1'], $headers)
        ->assertStatus(409)->assertJsonPath('error.code', 'precondition_failed');

    $reconciler = app(ReviewReconciler::class);
    expect($reconciler->run('62', 10))->toBe(0)->and($reconciler->run('61', 10))->toBe(1);
    $this->postJson($url, ['approved' => true, 'digest' => $proposal->digest, 'command_id' => 'edit-1'], $headers)
        ->assertOk()->assertJsonPath('data.won', true);
    $decisionAt = $rows->value('decided_at');
    $dispatches = app(ApprovedDispatches::class);
    $scope = new CommandScope($this->fixture->context, $this->fixture->node->id, 'edit-1');
    $lease = $dispatches->claim($scope, $proposal->proposal_id);
    expect($lease)->toBeString();
    $receipt = commitMirrorOwner($this->fixture, $proposal);
    expect($this->fixture->snapshot()->stateVersion)->toBe($this->originalVersion + 2);
    $this->fixture->revoke();
    expect($this->fixture->call(OfficeOperation::Status, ['command_id' => 'edit-1'])->errorCode)->toBe(ErrorCode::ResourceUnavailable);
    expect($dispatches->finish($scope, $proposal->proposal_id, $lease, 'exhausted'))->toBeFalse();
    if ($retryDispatch) {
        $this->fixedClock->advanceSeconds(61);
        $this->app->call([new DispatchApprovedCommand('61', $proposal->proposal_id), 'handle']);
    }
    $dispatch = $this->db->query('ai_dispatches')->where('proposal_id', $proposal->proposal_id);
    expect($dispatch->value('state'))->toBe($retryDispatch ? 'ready' : 'leased');
    $this->artisan('vaulter-ai:review-reconcile', ['--tenant' => '61'])->assertSuccessful();

    $suggestions = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'));
    expect($rows->value('phase'))->toBe('committed')->and((int) $rows->value('delivered_version'))->toBe(3)
        ->and($suggestions->count())->toBe(1)->and($suggestions->value('state'))->toBe('accepted')
        ->and($suggestions->value('receipt_id'))->toBe($receipt)
        ->and($this->db->parseUtcTimestamp($suggestions->value('decided_at')))->toEqual($this->db->parseUtcTimestamp($decisionAt))
        ->and($this->db->query('ai_proposals')->count())->toBe(1)
        ->and($this->db->query('ai_dispatches')->count())->toBe(1)
        ->and($this->db->query('ai_owner_routes')->value('receipt_id'))->toBe($receipt)
        ->and($this->fixture->call(OfficeOperation::Status, ['command_id' => 'edit-1'])->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($reconciler->run('61', 10))->toBe(0);

    $payload = $this->db->query('ai_proposal_payloads')->where('proposal_id', $proposal->proposal_id);
    expect($payload->exists())->toBeTrue();
    $this->fixedClock->advanceSeconds(3601);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($payload->exists())->toBeFalse()->and($dispatch->value('state'))->toBe('delivered');
})->with(['crashed worker' => false, 'retried worker' => true]);

it('recovers a lost acknowledgement and fences a version one lease replaced by version three', function (): void {
    $proposal = $this->fixture->prepare();
    $real = $this->port;
    $fixture = $this->fixture;
    $db = $this->db;
    $reconciler = app(ReviewReconciler::class);
    $switched = false;
    app()->instance(ProposalMirrorPort::class, observeReviewPort($real, function (OfficeMirrorState $event, ?DriveContext $context) use (
        $real, $db, $fixture, $proposal, $reconciler, &$switched,
    ): MirrorResult {
        if ($event->sourceVersion === 1) {
            expect($reconciler->run('61', 1))->toBe(0);
            app(OfficeWorkspaceService::class)->decideProposal($fixture->context, $proposal->proposal_id, $proposal->digest, true, 'edit-1', true);
            commitMirrorOwner($fixture, $proposal);
            $reconciler->run('61', 1);
            $switched = true;
            expect((int) $db->query(OfficeReviewNotifications::TABLE)->value('delivered_version'))->toBe(0);
        } else {
            $real->project($event, $context);
            // Persist Review, then lose the response before the Office ACK.
            $db->query(OfficeReviewNotifications::TABLE)->update(['lease_token' => null, 'lease_expires_at' => null]);

            return MirrorResult::AlreadyApplied;
        }

        return $real->project($event, $context);
    }));
    expect($reconciler->run('61', 1))->toBe(1)->and($switched)->toBeTrue()
        ->and((int) $db->query(OfficeReviewNotifications::TABLE)->value('delivered_version'))->toBe(0);
    app()->instance(ProposalMirrorPort::class, $real);
    expect($reconciler->run('61', 1))->toBe(1)
        ->and((int) $db->query(OfficeReviewNotifications::TABLE)->value('delivered_version'))->toBe(3);
    $suggestions = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'));
    expect($suggestions->count())->toBe(1)->and((int) $suggestions->value('version'))->toBe(1);
});

it('stops at ten failures with an operator diagnostic and resumes on the same command', function (): void {
    $this->fixture->prepare();
    $real = $this->port;
    $logger = $this->mock(LoggerInterface::class);
    $logger->shouldReceive('warning')->once()->with('Office Review projection needs attention.', Mockery::on(
        static fn (array $fields): bool => $fields['reason'] === 'storage_unavailable' && isset($fields['id']),
    ));
    $calls = 0;
    app()->instance(ProposalMirrorPort::class, observeReviewPort($real, static function () use (&$calls): never {
        $calls++;
        throw new PDOException('temporary test outage');
    }));
    $reconciler = app(ReviewReconciler::class);
    $rows = $this->db->query(OfficeReviewNotifications::TABLE);
    for ($attempt = 1; $attempt <= 10; $attempt++) {
        expect($reconciler->run('61', 10))->toBe(1)->and((int) $rows->value('attempts'))->toBe($attempt);
        if ($attempt < 10) {
            expect($reconciler->run('61', 10))->toBe(0);
        }
        $this->fixedClock->advanceSeconds(301);
    }
    expect($reconciler->run('61', 10))->toBe(0)->and($calls)->toBe(10)->and($rows->value('available_at'))->toBeNull();
    app()->instance(ProposalMirrorPort::class, $real);
    $this->artisan('vaulter-ai:review-reconcile', ['--tenant' => '61', '--retry-failed' => true])->assertSuccessful();
    expect((int) $rows->value('delivered_version'))->toBe(1)->and((int) $rows->value('attempts'))->toBe(0);
});

it('preserves Workspace with an absent or incompatible Review port and backfills after installation', function (): void {
    app()->offsetUnset(ProposalMirrorPort::class);
    $this->fixture->prepare();
    $rows = $this->db->query(OfficeReviewNotifications::TABLE);
    expect($rows->count())->toBe(0);

    $real = $this->port;
    app()->instance(ProposalMirrorPort::class, observeReviewPort($real, static fn (): never => throw new LogicException('Incompatible port called'), 2));
    $this->fixture->prepare();
    expect($rows->count())->toBe(0)->and(app(ReviewReconciler::class)->run('61', 10))->toBe(0);

    app()->instance(ProposalMirrorPort::class, $real);
    $this->artisan('vaulter-ai:review-reconcile', ['--tenant' => '61', '--backfill' => true])->assertSuccessful();
    $this->artisan('vaulter-ai:review-reconcile', ['--tenant' => '61', '--backfill' => true])->assertSuccessful();
    expect($rows->count())->toBe(2)
        ->and($this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'))->count())->toBe(2);
});

function createWorkspaceReviewRun(OfficeWorkspaceService $workspace, TextCommandFixture $fixture): array
{
    return $workspace->createDraftRun($fixture->context, 'draft', 'review-workspace', 'Update payment days', [[
        'resource_id' => $fixture->node->id,
        'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
        'command' => 'text.replace_exact@1',
        'arguments' => ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'],
    ]]);
}

it('checks the current viewer before exposing a protected proposal in Workspace list, detail or run', function (): void {
    $fixture = $this->fixture;
    $reader = TestActor::query()->create(['name' => 'Reader', 'email' => 'reader-mirror@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($reader), RoleRegistry::READER));
    $viewer = new CallContext('61', 'default', 'user/'.$reader->getKey(), driveId: $fixture->context->driveId, actor: $reader);
    $workspace = app(OfficeWorkspaceService::class);
    $run = createWorkspaceReviewRun($workspace, $fixture);
    $card = $run['resources'][0]['proposal'];
    $id = $card['proposal_id'];
    expect($card['diff']['expected'])->toBe('15')->and($card['diff']['replacement'])->toBe('30')
        ->and($workspace->showProposal($viewer, $id)['diff'])->toBe($card['diff']);

    app()->instance(ProposalVisibilityPolicy::class, new class((string) $reader->getKey()) implements ProposalVisibilityPolicy
    {
        public function __construct(private readonly string $deniedActor) {}

        public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool
        {
            return (string) $viewer->actor->ref()->id !== $this->deniedActor || $blockId !== 'p42';
        }
    });

    expect($workspace->listProposals($viewer, $fixture->node->id))->toBe([])
        ->and(fn () => $workspace->showProposal($viewer, $id))->toThrow(OfficeException::class)
        ->and($workspace->showProposal($fixture->context, $id)['diff'])->toBe($card['diff']);
    $resource = $workspace->showRun($viewer, $run['run_id'])['resources'][0];
    expect($resource['visible'])->toBeTrue()
        ->and($resource['proposal'])->toBeNull()
        ->and($resource['latest_read']['data'])->toBeNull();
});

it('withholds Workspace evidence after the committed proposal payload is pruned', function (): void {
    $fixture = $this->fixture;
    $workspace = app(OfficeWorkspaceService::class);
    $run = createWorkspaceReviewRun($workspace, $fixture);
    $proposal = $run['resources'][0]['proposal'];
    $id = $proposal['proposal_id'];
    $workspace->decideProposal($fixture->context, $id, $proposal['digest'], true, 'pruned-edit');
    $this->app->call([new DispatchApprovedCommand('61', $id), 'handle']);
    expect(app(ReviewReconciler::class)->run('61', 10))->toBe(1);
    $committed = $workspace->showProposal($fixture->context, $id);
    expect($committed['execution']['owner_status'])->toBe('committed')
        ->and($committed['diff']['replacement'])->toBe('30')
        ->and(data_get($committed, 'verification.checks.0.actual'))->toBe('30');

    $this->fixedClock->advanceSeconds(3601);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($this->db->query('ai_proposal_payloads')->where('proposal_id', $id)->exists())->toBeFalse();
    expect($workspace->listProposals($fixture->context, $fixture->node->id))->toBe([])
        ->and(fn () => $workspace->showProposal($fixture->context, $id))->toThrow(OfficeException::class);
    $resource = $workspace->showRun($fixture->context, $run['run_id'])['resources'][0];
    expect($resource['visible'])->toBeTrue()
        ->and($resource['proposal'])->toBeNull()
        ->and($resource['verification']['checks'])->toBeNull();
});

it('shows reread guidance and disables approval in all Workspace cards for a stale target', function (): void {
    $fixture = $this->fixture;
    $workspace = app(OfficeWorkspaceService::class);
    $run = createWorkspaceReviewRun($workspace, $fixture);
    $initial = $run['resources'][0]['proposal'];
    expect($initial['approval']['can_approve'])->toBeTrue();

    $fixture->edit('p42', static function (array $children): array {
        $children[1]['text'] = '20';

        return $children;
    });

    $resource = $workspace->showRun($fixture->context, $run['run_id'])['resources'][0];
    $cards = [
        $workspace->showProposal($fixture->context, $initial['proposal_id']),
        $workspace->listProposals($fixture->context, $fixture->node->id)[0],
        $resource['proposal'],
    ];
    foreach ($cards as $card) {
        expect($card['compatibility'])->toBe(['state' => 'conflict', 'reason' => 'precondition_failed', 'next_action' => 'reread'])
            ->and($card['approval']['can_approve'])->toBeFalse();
    }
    expect($resource['requires_reread'])->toBeTrue();
});

it('supersedes an approved mirror when dispatch is exhausted or commit expires before settlement', function (bool $dispatch, bool $expire): void {
    $fixture = $this->fixture;
    $prepared = $fixture->prepare();
    $workspace = app(OfficeWorkspaceService::class);
    $reconciler = app(ReviewReconciler::class);
    expect($reconciler->run('61', 10))->toBe(1)
        ->and($workspace->decideProposal($fixture->context, $prepared->proposal_id, $prepared->digest, true, 'expired-edit')['won'])->toBeTrue()
        ->and($reconciler->run('61', 10))->toBe(1);
    if ($expire) {
        $this->fixedClock->advanceSeconds(3601);
    } else {
        config()->set('vaulter-ai.profiles.documents.approval', 'automatic');
        $this->fixedClock->advanceSeconds(61);
    }

    if ($dispatch) {
        $this->app->call([new DispatchApprovedCommand('61', $prepared->proposal_id), 'handle']);
        expect($this->db->query('ai_dispatches')->value('state'))->toBe('exhausted');
    } else {
        $result = $fixture->call(OfficeOperation::Commit, $fixture->commitInput($prepared, 'expired-edit'));
        expect($result->errorCode)->toBe(ErrorCode::ProposalExpired);
    }

    if (! $expire) {
        config()->set('vaulter-ai.profiles.documents.approval', 'human');
        expect($fixture->call(OfficeOperation::Commit, $fixture->commitInput($prepared, 'expired-edit'))->errorCode)
            ->toBe(ErrorCode::PreconditionFailed);
    }

    expect($reconciler->run('61', 10))->toBe(1)
        ->and($reconciler->run('61', 10))->toBe(0)
        ->and($fixture->snapshot()->stateVersion)->toBe($this->originalVersion);
    $desired = $this->db->query(OfficeReviewNotifications::TABLE)->first();
    $suggestion = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'))->first();
    expect($desired->phase)->toBe('superseded')
        ->and($desired->reason)->toBe($expire ? 'proposal_expired' : 'dispatch_exhausted')
        ->and($desired->reconcile_at)->toBeNull()
        ->and($suggestion->state)->toBe('superseded')
        ->and($suggestion->receipt_id)->toBeNull();

    if (! $expire) {
        // Exercise the mirror fence independently from the exhausted dispatch.
        $this->db->query('ai_dispatches')->where('proposal_id', $prepared->proposal_id)->update(['state' => 'ready']);
        expect($fixture->call(OfficeOperation::Commit, $fixture->commitInput($prepared, 'expired-edit'))->errorCode)
            ->toBe(ErrorCode::PreconditionFailed);
        $this->app->call([new DispatchApprovedCommand('61', $prepared->proposal_id), 'handle']);
        expect($this->db->query('ai_dispatches')->value('state'))->toBe('exhausted')
            ->and($this->reviewDb->connection()->table($this->reviewDb->table('ai_text_commands'))->where('proposal_id', $prepared->proposal_id)->exists())
            ->toBeFalse()
            ->and($fixture->snapshot()->stateVersion)->toBe($this->originalVersion);
    }
})->with([
    'expired dispatch' => [true, true],
    'expired direct commit' => [false, true],
    'exhausted before expiry' => [true, false],
]);

it('keeps the competing browser edit and closes a stale approved target without a receipt', function (): void {
    $prepared = $this->fixture->prepare();
    $workspace = app(OfficeWorkspaceService::class);
    $reconciler = app(ReviewReconciler::class);
    $reconciler->run('61', 1);
    $decision = $workspace->decideProposal($this->fixture->context, $prepared->proposal_id, $prepared->digest, true, 'same-target', true);
    expect($decision['won'])->toBeTrue();

    $other = $this->fixture->prepare();
    $snapshot = $this->fixture->edit('p42', static function (array $children): array {
        $children[1]['text'] = '20';

        return $children;
    });
    $show = $workspace->showProposal($this->fixture->context, $other->proposal_id);
    expect($show['compatibility']['state'])->toBe('conflict')
        ->and($show['compatibility']['next_action'])->toBe('reread')
        ->and($show['approval']['can_approve'])->toBeFalse();
    $this->postJson(route('vaulter-ai.workspace.proposals.decide', ['id' => $other->proposal_id]), [
        'approved' => true, 'digest' => $other->digest, 'command_id' => 'another-target',
    ], ['Authorization' => 'Bearer scenario-test-token', 'X-Vaulter-Decision-Replay' => 'strict-v1'])
        ->assertStatus(409)->assertJsonPath('error.code', 'precondition_failed');
    $this->fixture->call(OfficeOperation::Commit, $this->fixture->commitInput($prepared, 'same-target'));
    $reconciler->run('61', 10);
    $state = $this->fixture->snapshot();
    $mirror = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'))->where('proposal_id', $prepared->proposal_id)->first();
    expect($state->stateVersion)->toBe($snapshot->stateVersion)
        ->and($state->content->toArray()['content'][2]['content'][1]['text'])->toBe('20')
        ->and($mirror->state)->toBe('superseded')->and($mirror->receipt_id)->toBeNull()
        ->and($this->db->query(OfficeReviewNotifications::TABLE)->where('proposal_id', $prepared->proposal_id)->value('phase'))->toBe('conflict');
});

it('closes dispatch and prunes the expired proposal when access is revoked before the first dispatch', function (): void {
    $fixture = $this->fixture;
    Documents::in($fixture->drive->actingAs($fixture->actor))->collaborationSession($fixture->node);
    $proposal = $fixture->prepare();
    $reconciler = app(ReviewReconciler::class);
    expect($reconciler->run('61', 1))->toBe(1);
    $workspace = app(OfficeWorkspaceService::class);
    expect($workspace->decideProposal($fixture->context, $proposal->proposal_id, $proposal->digest, true, 'missing-live-edit', true)['won'])
        ->toBeTrue()
        ->and($reconciler->run('61', 1))->toBe(1);
    $dispatch = $this->db->query('ai_dispatches')->where('proposal_id', $proposal->proposal_id);
    $payload = $this->db->query('ai_proposal_payloads')->where('proposal_id', $proposal->proposal_id);
    expect($workspace->showProposal($fixture->context, $proposal->proposal_id)['execution']['owner_status'])->toBe('pending_dispatch');
    $fixture->revoke();
    $this->app->call([new DispatchApprovedCommand('61', $proposal->proposal_id), 'handle']);
    expect((clone $dispatch)->value('state'))->toBe('ready');
    $this->fixedClock->advanceSeconds(3601);
    expect($fixture->call(OfficeOperation::Status, ['command_id' => 'missing-live-edit'])->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($reconciler->run('61', 10))->toBe(1)
        ->and($this->db->query(OfficeReviewNotifications::TABLE)->value('phase'))->toBe('superseded')
        ->and($this->db->query(OfficeReviewNotifications::TABLE)->value('reason'))->toBe(ErrorCode::ProposalExpired->value)
        ->and($this->db->query('ai_owner_routes')->value('receipt_id'))->toBeNull()
        ->and((clone $dispatch)->value('state'))->toBe('exhausted');

    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::WRITER));
    expect($workspace->showProposal($fixture->context, $proposal->proposal_id)['execution']['owner_status'])->toBe('rejected')
        ->and((clone $payload)->exists())->toBeTrue();
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($payload->exists())->toBeFalse();
});

it('retries expired approved proposals until the owner settlement reader is available', function (bool $committed): void {
    $fixture = $this->fixture;
    $proposal = $fixture->prepare();
    $workspace = app(OfficeWorkspaceService::class);
    $registry = new OfficeRegistry;
    $notifications = app()->makeWith(OfficeReviewNotifications::class, ['registry' => $registry]);
    $reconciler = app()->makeWith(ReviewReconciler::class, ['notifications' => $notifications]);
    expect($reconciler->run('61', 10))->toBe(1)
        ->and($workspace->decideProposal($fixture->context, $proposal->proposal_id, $proposal->digest, true, 'retry-settlement')['won'])->toBeTrue()
        ->and($reconciler->run('61', 10))->toBe(1);
    $receipt = $committed ? commitMirrorOwner($fixture, $proposal) : null;

    $this->fixedClock->advanceSeconds(3601);
    $projection = $this->db->query(OfficeReviewNotifications::TABLE)->where('proposal_id', $proposal->proposal_id);
    $dispatch = $this->db->query('ai_dispatches')->where('proposal_id', $proposal->proposal_id);
    expect($reconciler->run('61', 10))->toBe(0)
        ->and((clone $projection)->value('phase'))->toBe('approved')
        ->and($this->db->parseUtcTimestamp((clone $projection)->value('reconcile_at')))->toBeGreaterThan($this->fixedClock->now())
        ->and((clone $dispatch)->value('state'))->toBe('ready');
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($this->db->query('ai_proposal_payloads')->where('proposal_id', $proposal->proposal_id)->exists())->toBeTrue();

    $registry->registerOwner(ReplaceExact::COMMAND, 'snapshot', app(SingleTextOwner::class));
    expect($reconciler->run('61', 10))->toBe(0);
    $this->fixedClock->advanceSeconds(61);
    expect($reconciler->run('61', 10))->toBe(1)
        ->and((clone $projection)->value('phase'))->toBe($committed ? 'committed' : 'superseded')
        ->and((clone $projection)->value('receipt_id'))->toBe($receipt);
})->with(['no owner command' => false, 'settled owner command' => true]);

it('reconciles a settled live-journal command after public access is revoked', function (): void {
    $fixture = $this->fixture;
    Documents::in($fixture->drive->actingAs($fixture->actor))->collaborationSession($fixture->node);
    $proposal = $fixture->prepare();
    $reconciler = app(ReviewReconciler::class);
    expect($reconciler->run('61', 1))->toBe(1);
    $workspace = app(OfficeWorkspaceService::class);
    expect($workspace->decideProposal($fixture->context, $proposal->proposal_id, $proposal->digest, true, 'live-edit', true)['won'])->toBeTrue();
    $response = $fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal, 'live-edit'));
    expect($response->result->state)->toBe('running');
    $fixture->revoke();
    $this->fixedClock->advanceSeconds(3601);
    expect($fixture->call(OfficeOperation::Status, ['command_id' => 'live-edit'])->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($reconciler->run('61', 10))->toBe(1)
        ->and($this->db->query(OfficeReviewNotifications::TABLE)->value('phase'))->toBe('approved');
    $this->fixedClock->advanceSeconds(61);

    $grant = $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::WRITER));
    $claimed = $this->hubAcquireAndClaimNext((string) Str::uuid());
    $settled = $this->hubSettleReplacementCommit($claimed)->assertOk();
    $receipt = $settled->json('receipt_id');
    expect($settled->json('state'))->toBe('committed')->and($receipt)->toBeString();
    $fixture->drive->access()->revoke($fixture->drive->root()->id, $grant->id);
    expect($fixture->call(OfficeOperation::Status, ['command_id' => 'live-edit'])->errorCode)->toBe(ErrorCode::ResourceUnavailable)
        ->and($fixture->call(OfficeOperation::Verify, ['receipt_id' => $receipt, 'mode' => 'at_commit'])->errorCode)->toBe(ErrorCode::ResourceUnavailable);
    expect($reconciler->run('61', 10))->toBe(1);
    $row = $this->db->query(OfficeReviewNotifications::TABLE)->first();
    $mirror = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'))->first();
    expect($row->phase)->toBe('committed')->and($row->receipt_id)->toBe($receipt)
        ->and($mirror->state)->toBe('accepted')->and($mirror->receipt_id)->toBe($receipt);
});

it('uses the Vaulter prefix for legacy suggestions and warns only once across scopes', function (bool $approve): void {
    $logger = $this->spy(LoggerInterface::class);
    config(['vaulter-ai-documents.review_mirror.legacy' => true]);
    expect(app(ProposalSuggestionPort::class))->toBeInstanceOf(OfficeReviewNotifications::class);
    $logger->shouldNotHaveReceived('warning');

    config(['vaulter-ai-documents.review_mirror.enabled' => false]);
    $this->app->forgetScopedInstances();
    $proposal = $this->fixture->prepare();
    $suggestion = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'))
        ->where('proposal_id', $proposal->proposal_id);
    expect($suggestion->value('state'))->toBe('open');
    $logger->shouldHaveReceived('warning')->with(Mockery::pattern('/review_mirror\.legacy.*deprecated/'));

    $this->app->forgetScopedInstances();
    expect(app(ProposalSuggestionPort::class))->toBeInstanceOf(ProposalSuggestionBridge::class);
    app(OfficeWorkspaceService::class)->decideProposal($this->fixture->context, $proposal->proposal_id, $proposal->digest, $approve, 'edit-1');
    if ($approve) {
        $commit = $this->fixture->call(OfficeOperation::Commit, $this->fixture->commitInput($proposal));
        expect($commit->ok)->toBeTrue();
    }
    expect($suggestion->value('state'))->toBe($approve ? 'accepted' : 'rejected');
    $logger->shouldHaveReceived('warning')->once();
})->with([true, false]);

it('backfills a real legacy suggestion without replacing its UUID', function (): void {
    $fixture = $this->fixture;
    app()->offsetUnset(ProposalMirrorPort::class);
    $prepared = $fixture->prepare();
    $plan = app(Proposals::class)->find($fixture->context, $fixture->node->id, $prepared->proposal_id)->plan;
    $facts = $plan->preconditions;
    $review = app(ReviewManager::class)->suggestions($fixture->drive->actingAs($fixture->actor));
    $id = (string) Str::uuid7();
    $legacy = $review->save($fixture->node->id, new TextSuggestionInput(
        $id, $id, $plan->base->generation, $plan->base->position, $facts['schema'], 'p42',
        $facts['start_utf16'], $facts['start_utf16'] + $facts['length_utf16'], '15', '30', $plan->proposalId,
    ));
    expect($review->list($fixture->node->id))->toBe([]);
    app()->instance(ProposalMirrorPort::class, $this->port);
    $this->artisan('vaulter-ai:review-reconcile', ['--tenant' => '61', '--backfill' => true])->assertSuccessful();
    expect($review->find($fixture->node->id, $legacy->id)->officePhase)->toBe('prepared')
        ->and($this->db->query('ai_review_backfills')->value('legacy_cursor'))->toBe($legacy->id);
    $this->artisan('vaulter-ai:review-reconcile', ['--tenant' => '61', '--backfill' => true])->assertSuccessful();
    expect(array_column($review->list($fixture->node->id), 'id'))->toBe([$legacy->id]);
});

it('retains the encrypted payload through expiry until the terminal mirror is delivered', function (): void {
    $prepared = $this->fixture->prepare();
    $reconciler = app(ReviewReconciler::class);
    expect($reconciler->run('61', 10))->toBe(1);
    $this->fixedClock->advanceSeconds(3601);
    $payload = $this->db->query('ai_proposal_payloads')->where('proposal_id', $prepared->proposal_id);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect((clone $payload)->exists())->toBeTrue();
    expect($reconciler->run('61', 10))->toBe(1);
    $row = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'))->first();
    expect($row->receipt_id)->toBeNull()
        ->and($row->state)->toBe('superseded')
        ->and($this->db->query(OfficeReviewNotifications::TABLE)->value('phase'))->toBe('expired');
    $this->artisan('office:prune-data')->assertSuccessful();
    expect((clone $payload)->exists())->toBeFalse()
        ->and($this->db->query(OfficeReviewNotifications::TABLE)->count())->toBe(0);
});

it('separates the decision from execution and repeats a settled projection without a second change', function (bool $approve): void {
    $fixture = $this->fixture;
    $proposal = $fixture->prepare();
    $real = $this->port;
    $events = [];
    app()->instance(ProposalMirrorPort::class, observeReviewPort($real, static function (OfficeMirrorState $event, ?DriveContext $context) use ($real, &$events) {
        $events[] = $event;

        return $real->project($event, $context);
    }));
    $reconciler = app(ReviewReconciler::class);
    $reconciler->run('61', 10);
    $command = $approve ? 'office-decision-1' : 'issuer=42/решение-2';
    app(OfficeWorkspaceService::class)->decideProposal(
        $fixture->context, $proposal->proposal_id, $proposal->digest, $approve, $command, true,
    );
    $reconciler->run('61', 10);
    $decision = $events[array_key_last($events)];
    expect($decision->receiptId)->toBeNull()->and($decision->decidedBySubject)->toBe($fixture->context->effectiveSubject);
    if (property_exists(OfficeMirrorState::class, 'executorSubject')) {
        expect($decision->executorSubject)->toBeNull()
            ->and($decision->decisionId)->toBe($command)->and($decision->commandId)->toBeNull();
    }
    if ($approve) {
        $receipt = commitMirrorOwner($fixture, $proposal);
        $this->fixedClock->advanceSeconds(61);
        $reconciler->run('61', 10);
        $settled = $events[array_key_last($events)];
        expect($settled->receiptId)->toBe($receipt);
        if (property_exists(OfficeMirrorState::class, 'executorSubject')) {
            expect($settled->executorSubject)->toBe($fixture->context->effectiveSubject)
                ->and($settled->decisionId)->toBe($command)->and($settled->commandId)->toBe($command);
        }
    }
    $reconciler->run('61', 10);
    $rows = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'));
    expect($rows->count())->toBe(1)
        ->and($rows->value('receipt_id'))->toBe($approve ? $receipt : null)
        ->and($fixture->snapshot()->stateVersion)->toBe($this->originalVersion + (int) $approve);
})->with([true, false]);

it('refreshes only an acknowledged terminal event once edit authority is restored', function (): void {
    if (! property_exists(OfficeMirrorState::class, 'executorSubject')) {
        $this->markTestSkipped('Requires Editor Pro Review with terminal history recovery.');
    }
    $fixture = $this->fixture;
    $proposal = $fixture->prepare();
    $reconciler = app(ReviewReconciler::class);
    expect($reconciler->refreshHistory('61', $proposal->proposal_id))->toBeNull();
    app(OfficeWorkspaceService::class)->decideProposal(
        $fixture->context, $proposal->proposal_id, $proposal->digest, true, 'edit-recovered', true,
    );
    $receipt = commitMirrorOwner($fixture, $proposal);
    $resolver = app(ApprovedCommandContextResolver::class);
    app()->offsetUnset(ApprovedCommandContextResolver::class);
    try {
        $reconciler->run('61', 10);
    } finally {
        app()->instance(ApprovedCommandContextResolver::class, $resolver);
    }
    $rows = $this->reviewDb->connection()->table($this->reviewDb->table('document_suggestions'));
    expect($rows->count())->toBe(0)
        ->and($this->db->query(OfficeReviewNotifications::TABLE)->value('delivery_result'))->toBe('workspace_only');
    $options = ['--tenant' => '61', '--refresh-proposal' => $proposal->proposal_id];
    $this->artisan('vaulter-ai:review-reconcile', $options)->expectsOutput('projected')->assertSuccessful();
    $this->artisan('vaulter-ai:review-reconcile', $options)->expectsOutput('already_applied')->assertSuccessful();
    expect($rows->count())->toBe(1)
        ->and($rows->value('receipt_id'))->toBe($receipt)
        ->and($this->db->query('ai_dispatches')->count())->toBe(1)
        ->and($fixture->snapshot()->stateVersion)->toBe($this->originalVersion + 1);
});

it('keeps reconciliation inside the caller tenant before retry and claim writes', function (): void {
    $this->fixture->prepare();
    $rows = $this->db->query(OfficeReviewNotifications::TABLE);
    $rows->update(['attempts' => 10]);
    $reconciler = app(ReviewReconciler::class);

    Context::scope(function () use ($reconciler, $rows): void {
        expect(fn () => $reconciler->run('61', 1, retryFailed: true))->toThrow(InvalidArgumentException::class)
            ->and($reconciler->run(null, 1))->toBe(0)
            ->and((int) $rows->value('attempts'))->toBe(10)
            ->and(RestoreTenantContext::current())->toBe('62');
    }, [RestoreTenantContext::CONTEXT_KEY => '62']);

    Context::scope(function () use ($reconciler): void {
        expect($reconciler->run(null, 1, retryFailed: true))->toBe(1)
            ->and(RestoreTenantContext::current())->toBe('61');
    }, [RestoreTenantContext::CONTEXT_KEY => '61']);
});

it('scopes an unqualified scheduled run before claiming any host-owned work', function (): void {
    $this->fixture->prepare();
    $host = new class implements HostTenantResolver
    {
        public ?string $tenant = null;

        public function current(): ?string
        {
            return $this->tenant;
        }
    };
    app()->instance(TenantResolver::class, $host);
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $host::class));
    $reconciler = app(ReviewReconciler::class);
    $rows = $this->db->query(OfficeReviewNotifications::TABLE);
    foreach ([null, '62'] as $active) {
        $host->tenant = $active;
        expect($reconciler->run(null, 1))->toBe(0)
            ->and($rows->value('lease_token'))->toBeNull()
            ->and((int) $rows->value('delivered_version'))->toBe(0);
    }
    expect(fn () => $reconciler->run('61', 1))->toThrow(InvalidArgumentException::class)
        ->and($rows->value('lease_token'))->toBeNull();

    // A host may install its own resolver instance without a configured resolver class.
    app()->instance(TenancyOptions::class, new TenancyOptions(true));
    $host->tenant = null;
    expect($reconciler->run(null, 1))->toBe(0)
        ->and(fn () => $reconciler->run(null, 1, retryFailed: true))->toThrow(InvalidArgumentException::class);
    $rows->update(['attempts' => 10]);
    $host->tenant = '61';
    expect($reconciler->run(null, 1, retryFailed: true))->toBe(1)
        ->and(RestoreTenantContext::current())->toBeNull()
        ->and(app(TenantResolver::class))->toBe($host);
});

it('contains unexpected and non-retryable mirror failures without stalling later rows', function (): void {
    $first = $this->fixture->prepare();
    $second = $this->fixture->prepare();
    $inner = $this->port;
    $flaky = new class($inner, $first->proposal_id) implements ProposalMirrorPort
    {
        public function __construct(
            private ProposalMirrorPort $inner,
            private string $failingProposalId,
        ) {}

        public function contractVersion(): int
        {
            return $this->inner->contractVersion();
        }

        public function project(OfficeMirrorState $event, ?DriveContext $editContext): MirrorResult
        {
            if ($event->proposalId === $this->failingProposalId) {
                throw new RuntimeException('boom');
            }

            return $this->inner->project($event, $editContext);
        }

        public function scanLegacyProposals(string $tenantId, ?string $cursor, int $limit): LegacyMirrorPage
        {
            return $this->inner->scanLegacyProposals($tenantId, $cursor, $limit);
        }

        public function attachLegacySuggestion(LegacyMirrorKey $key, OfficeMirrorState $authoritative): LegacyAttachResult
        {
            return $this->inner->attachLegacySuggestion($key, $authoritative);
        }
    };
    app()->instance(ProposalMirrorPort::class, $flaky);
    $reconciler = app(ReviewReconciler::class);
    expect($reconciler->run('61', 2))->toBe(2);
    $rows = $this->db->query(OfficeReviewNotifications::TABLE)->get()->keyBy('proposal_id');
    expect((int) $rows[$first->proposal_id]->attempts)->toBe(1)
        ->and($rows[$first->proposal_id]->last_error)->toBe('unexpected')
        ->and((int) $rows[$second->proposal_id]->delivered_version)->toBeGreaterThan(0);
});

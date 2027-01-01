<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Vaulter\Ai\Core\Contracts\GuardedHostCommandExecutor;
use Vaulter\Ai\Core\Contracts\HostCommandExecutor;
use Vaulter\Ai\Core\Contracts\ProposalCommitGuard;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\Commit;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Writing\HostExecutorCommandOwner;
use Vaulter\Ai\Mail\Commands\DraftMailReply;
use Vaulter\Ai\Mail\Contracts\MailCommandExecutor;
use Vaulter\Ai\Mail\Writing\MailCommandOwner;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TextCommandFixture;

uses(OfficeTestCase::class);

class RecordingHostCommandExecutor implements HostCommandExecutor
{
    /** @var array<string, CommandOutcome> */
    protected array $outcomes = [];

    /** @var list<array{CommandScope, PreparedPlan, int}> */
    public array $writes = [];

    public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
    {
        if (isset($this->outcomes[$scope->commandId])) {
            return $this->outcomes[$scope->commandId];
        }

        $this->writes[] = [$scope, $plan, app(OfficeDatabase::class)->connection()->transactionLevel()];

        return $this->outcomes[$scope->commandId] = new CommandOutcome($scope->commandId, 'committed', 'receipt-1', new Marker(1, 2));
    }

    public function status(CommandScope $scope): CommandOutcome
    {
        return $this->outcomes[$scope->commandId] ?? throw OfficeException::operationUnknown();
    }

    public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
    {
        return (object) ['context' => $context, 'resourceId' => $resourceId, 'receiptId' => $receiptId, 'mode' => $mode];
    }
}

class GuardedRecordingHostCommandExecutor extends RecordingHostCommandExecutor implements GuardedHostCommandExecutor
{
    public function commitGuarded(CommandScope $scope, PreparedPlan $plan, Closure $assertCanCommit): CommandOutcome
    {
        return app(OfficeDatabase::class)->transaction(function () use ($scope, $plan, $assertCanCommit): CommandOutcome {
            if (isset($this->outcomes[$scope->commandId])) {
                return $this->outcomes[$scope->commandId];
            }
            $assertCanCommit();

            return $this->commit($scope, $plan);
        }, $scope->context->tenantId);
    }
}

function hostCommandPlan(string $command = 'host.update@1', string $ownerKey = 'host@1'): PreparedPlan
{
    return new PreparedPlan('proposal', $command, 'doc', new Marker(1, 1), ApprovalMode::Human,
        'Update', [], '2030-01-01T00:00:00Z', str_repeat('a', 64), $ownerKey);
}

test('a missing host executor disables commands, status and verification', function (): void {
    $scope = new CommandScope(new CallContext('tenant', 'project', 'editor'), 'doc', 'cmd');
    $plan = hostCommandPlan();
    $owner = new HostExecutorCommandOwner($plan->ownerKey, [$plan->command]);

    expect($owner->supports($plan->command))->toBeFalse();
    expect(fn (): CommandOutcome => $owner->commit($scope, $plan))->toThrow(OfficeException::class, 'No HostCommandExecutor is configured.');
    expect(fn (): CommandOutcome => $owner->status($scope))->toThrow(OfficeException::class, 'Operation is unavailable.');
    expect(fn (): stdClass => $owner->verify($scope->context, 'doc', 'receipt', 'current'))->toThrow(OfficeException::class, 'No HostCommandExecutor is configured.');
});

test('a host owner delegates the exact scope and plan and replays the first outcome across owners', function (): void {
    $scope = new CommandScope(new CallContext('tenant', 'project', 'editor'), 'doc', 'cmd');
    $plan = hostCommandPlan();
    $executor = new RecordingHostCommandExecutor;
    $owner = new HostExecutorCommandOwner($plan->ownerKey, [$plan->command], $executor);
    expect($owner->key())->toBe('host@1');
    expect($owner->supports($plan->command, 'snapshot'))->toBeTrue();
    expect($owner->supports('host.other@1'))->toBeFalse();

    expect($owner->supportsGuardedCommit())->toBeFalse();
    expect(fn (): CommandOutcome => $owner->commitGuarded($scope, $plan, static fn (): never => throw new LogicException('Guard must not run.')))
        ->toThrow(OfficeException::class, 'The configured host executor does not support guarded commits.');
    expect($executor->writes)->toBe([]);

    $first = $owner->commit($scope, $plan);
    $retry = new HostExecutorCommandOwner($plan->ownerKey, [$plan->command], $executor);
    expect($retry->commit($scope, $plan))->toBe($first);
    expect($retry->status($scope))->toBe($first);
    expect($executor->writes)->toBe([[$scope, $plan, 0]]);
    expect((array) $retry->verify($scope->context, 'doc', 'receipt-1', 'current'))->toBe([
        'context' => $scope->context, 'resourceId' => 'doc', 'receiptId' => 'receipt-1', 'mode' => 'current',
    ]);
});

test('a guarded mail write still requires approved recipients and replays an existing outcome before rechecking them', function (): void {
    $scope = new CommandScope(new CallContext('tenant', 'project', 'editor'), 'doc', 'cmd');
    $plan = hostCommandPlan(DraftMailReply::COMMAND, MailCommandOwner::KEY);
    $executor = new class extends GuardedRecordingHostCommandExecutor implements MailCommandExecutor
    {
        public function recordRejection(CommandScope $scope): CommandOutcome
        {
            return $this->outcomes[$scope->commandId] = new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::PreconditionFailed);
        }
    };
    $owner = new MailCommandOwner($executor);
    expect(fn (): CommandOutcome => $owner->commitGuarded($scope, $plan, static function (): void {}))
        ->toThrow(OfficeException::class, 'Prepare the reply again with explicit recipients.');
    expect($executor->writes)->toBe([]);

    $recorded = $executor->recordRejection($scope);
    expect($owner->commitGuarded($scope, $plan, static fn (): never => throw OfficeException::preconditionFailed()))
        ->toBe($recorded);
    expect($executor->writes)->toBe([]);
});

test('commit checks the guard in a transaction and shares it only with opted-in hosts', function (bool $guarded): void {
    $fixture = new TextCommandFixture(app(Application::class));
    $input = $fixture->commitInput($fixture->prepare()) + ['resource_id' => $fixture->node->id];
    $request = new OfficeRequest(1, OfficeOperation::Commit, (object) $input);
    $executor = $guarded ? new GuardedRecordingHostCommandExecutor : new RecordingHostCommandExecutor;
    $owner = new HostExecutorCommandOwner('documents.single_text@1', ['text.replace_exact@1'], $executor);
    expect($owner->supportsGuardedCommit())->toBe($guarded);
    $registry = new OfficeRegistry;
    $registry->registerOwner('text.replace_exact@1', 'snapshot', $owner);
    $guard = new class implements ProposalCommitGuard
    {
        /** @var list<int> */
        public array $levels = [];

        public function blocksCommit(StoredProposal $proposal): bool
        {
            $this->levels[] = app(OfficeDatabase::class)->connection()->transactionLevel();

            return count($this->levels) === 1;
        }

        public function hasOwnerCommand(StoredProposal $proposal): bool
        {
            return false;
        }
    };
    $commit = app(Commit::class, ['registry' => $registry, 'commitGuard' => $guard]);
    expect(fn () => $commit->handle($fixture->context, $request))->toThrow(OfficeException::class, 'Precondition failed.');
    expect($executor->writes)->toBe([]);

    $result = $commit->handle($fixture->context, $request);
    expect($result->result?->receipt_id)->toBe('receipt-1');
    expect($commit->handle($fixture->context, $request)->toArray())->toBe($result->toArray());
    expect($guard->levels)->toBe([1, 1]);
    expect($executor->writes)->toHaveCount(1);
    expect($executor->writes[0][2])->toBe($guarded ? 1 : 0);
})->with(['legacy' => false, 'guarded' => true]);

<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Contracts\RunReportAccess;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Workspace\RunReport;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

test('one accepted action remains verifiable when a second action would exceed the run budget', function (): void {
    $fixture = new TextCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.documents.max_run_steps', 1);
    $ctx = $fixture->context;
    $runs = app(Runs::class);
    $run = $runs->createOrFind($ctx, 'laravel-ai', 'step-boundary', '1', ['prompt' => 'PRIVATE']);
    $commit = static fn (object $plan): array => app(StepCommitCoordinator::class)->executeOrResume(
        $ctx, $run->runId, $fixture->node->id, $plan->proposal_id, $plan->digest,
    );
    $first = $fixture->prepare();
    $accepted = $commit($first);
    $receipt = $accepted['response']->result->receipt_id;
    $blocked = $commit($fixture->prepare('30', '60'));
    expect($blocked['response']->errorCode)->toBe(ErrorCode::LimitExceeded)
        ->and($blocked['step'])->toBeNull()
        ->and($commit($first)['response']->result->receipt_id)->toBe($receipt)
        ->and($runs->listSteps($ctx, $run->runId))->toHaveCount(1);

    $summary = app(RunReport::class)->show($ctx, $run->runId);
    expect($summary['outcome'])->toBe('partially_applied')
        ->and($summary['limit_reason'])->toBe('max_run_steps')
        ->and($summary['next_action'])->toBe('new_run')
        ->and($summary['results'][0]['receipt_id'])->toBe($receipt)
        ->and(json_encode($summary, JSON_THROW_ON_ERROR))->not->toContain('PRIVATE', 'Pay within', 'replacement');
    $proof = $fixture->call(OfficeOperation::Verify, ['receipt_id' => $receipt, 'mode' => 'at_commit']);
    expect($proof->result->outcome)->toBe('passed');
});

test('the assigned operator sees only allowed identities after context pruning and loses them on reassignment', function (): void {
    $fixture = new TextCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.documents.run_context_ttl_seconds', 5);
    $ctx = $fixture->context;
    $runs = app(Runs::class);
    $run = $runs->createOrFind($ctx, 'agentools', 'handoff', '1', ['prompt' => 'PRIVATE']);
    $lease = $runs->claimLease($ctx, $run->runId, 90);
    $proposal = $fixture->prepare();
    $first = app(StepCommitCoordinator::class)->executeOrResume(
        $ctx, $run->runId, $fixture->node->id, $proposal->proposal_id, $proposal->digest,
    );
    $receipt = $first['response']->result->receipt_id;
    foreach (['current', 'at_commit'] as $mode) {
        $proof = $fixture->call(OfficeOperation::Verify, ['receipt_id' => $receipt, 'mode' => $mode]);
        $runs->recordStep($ctx, $run->runId, OfficeOperation::Verify, 'verified', $fixture->node->id,
            proposalId: $mode === 'current' ? $proposal->proposal_id : null, receiptId: $receipt, compactResult: $proof->toArray());
        expect(app(RunReport::class)->show($ctx, $run->runId)['results'][0]['verified_at_commit'])->toBe($mode === 'at_commit');
    }
    $runs->finishRun($ctx, $run->runId, $lease, 'completed');
    $reader = TestActor::query()->create(['name' => 'Lead', 'email' => 'lead@example.test']);
    $manager = new CallContext('61', 'default', 'user/'.$reader->getKey(), driveId: $ctx->driveId, actor: $reader);
    $policy = new class implements RunReportAccess
    {
        public ?string $assigned = null;

        public function canView(CallContext $viewer, string $runId, string $initiator): bool
        {
            return $this->assigned === $viewer->effectiveSubject;
        }
    };
    $this->app->instance(RunReportAccess::class, $policy);
    $report = app(RunReport::class);
    expect(fn () => $report->show($manager, $run->runId))->toThrow(OfficeException::class);
    $policy->assigned = $manager->effectiveSubject;
    $this->fixedClock->advanceSeconds(6);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($report->show($manager, $run->runId)['results'])->toBe([])
        ->and($runs->find($ctx, $run->runId)->input)->toBeNull()
        ->and(app(OfficeDatabase::class)->query('ai_run_steps')->where('run_id', $run->runId)->value('encrypted_resume_input'))->toBeNull();
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($reader), RoleRegistry::READER));
    $summary = $report->show($manager, $run->runId);
    expect($summary['results'][0]['receipt_id'])->toBe($receipt)
        ->and($summary['results'][0]['verified_at_commit'])->toBeTrue()
        ->and($summary['results'][0]['step_id'])->toBe(1)
        ->and($summary['context'])->toBe('pruned')
        ->and($summary['initiator'])->toBe($ctx->effectiveSubject);
    $policy->assigned = null;
    expect(fn () => $report->show($manager, $run->runId))->toThrow(OfficeException::class);
});

test('read and wall time limits survive a worker handoff', function (string $limit): void {
    $fixture = new TextCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.documents.'.$limit, 1);
    $runs = app(Runs::class);
    $ctx = $fixture->context;
    $run = $runs->createOrFind($ctx, 'chat', 'read-time', '1', []);
    $runs->admitTool($ctx, $run->runId, OfficeOperation::Read);
    $this->fixedClock->advanceSeconds(2);
    expect(fn () => app(Runs::class)->admitTool($ctx, $run->runId, OfficeOperation::Search))->toThrow(OfficeException::class);
    expect(app(RunReport::class)->show($ctx, $run->runId)['limit_reason'])->toBe($limit);
})->with(['max_run_reads', 'max_run_seconds']);

test('pruning defers an unknown owner result until the original receipt can be recovered', function (): void {
    $fixture = new TextCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.documents.run_context_ttl_seconds', 5);
    $ctx = $fixture->context;
    $runs = app(Runs::class);
    $run = $runs->createOrFind($ctx, 'agentools', 'ambiguous', '1', ['intent' => 'required']);
    $proposal = $fixture->prepare();
    $step = $runs->beginCommitStep($ctx, $run->runId, $fixture->node->id, $proposal->proposal_id, $proposal->digest, 'unknown');
    $applied = $fixture->call(OfficeOperation::Commit, $fixture->commitInput($proposal, 'unknown'));
    $runs->updateStep($ctx, $run->runId, $step->stepId, 'waiting', safeError: 'temporarily_unavailable');
    $this->fixedClock->advanceSeconds(6);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($runs->find($ctx, $run->runId)->input)->toBe(['intent' => 'required'])
        ->and($runs->findStep($ctx, $run->runId, $step->stepId)->resumeInput['digest'])->toBe($proposal->digest);
    $settled = app(StepCommitCoordinator::class)->resumeStep($ctx, $run->runId, $step->stepId);
    expect($settled['step']->receiptId)->toBe($applied->result->receipt_id);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($runs->find($ctx, $run->runId)->input)->toBeNull();
});

test('prune rechecks owner recovery after waiting for the run lock', function (): void {
    $fixture = new TextCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.documents.run_context_ttl_seconds', 5);
    $ctx = $fixture->context;
    $runs = app(Runs::class);
    $run = $runs->createOrFind($ctx, 'agentools', 'lock-snapshot', '1', ['intent' => 'required']);
    $step = $runs->recordStep($ctx, $run->runId, OfficeOperation::Commit, 'waiting',
        resourceId: $fixture->node->id, resumeInput: ['digest' => 'retained'], safeError: 'approval_required');
    $db = app(OfficeDatabase::class);
    $published = false;
    $db->connection()->listen(function (QueryExecuted $event) use ($db, $run, $step, &$published): void {
        if ($published || ! str_contains($event->sql, 'context_pruned_at') || ! str_contains($event->sql, 'order by')) {
            return;
        }
        // Model the state first visible to a new statement after lock acquisition.
        $published = true;
        $db->query('ai_run_steps')->where('run_id', $run->runId)->where('step_id', $step->stepId)
            ->update(['state' => 'dispatched', 'safe_error' => null]);
    });
    $this->fixedClock->advanceSeconds(6);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($published)->toBeTrue()
        ->and($runs->findStep($ctx, $run->runId, $step->stepId)->resumeInput['digest'])->toBe('retained');
});

test('missing tariff reports unknownCost separately from zero cost', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $ctx = $fixture->context;
    $runs = app(Runs::class);
    $run = $runs->createOrFind($ctx, 'chat', 'unknown-cost', '1', []);

    $summary = app(RunReport::class)->show($ctx, $run->runId);
    expect($summary['unknown_cost'])->toBeTrue()
        ->and($summary['unknownCost'])->toBeTrue()
        ->and($summary['cost'])->toBeNull()
        ->and($summary['unconfirmed_steps'])->toBe(0);
});

<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Jobs\ExecuteChatRun;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TextCommandFixture;

uses(OfficeTestCase::class);

test('default profiles get a deadline and pruning previews and backfills legacy runs from creation', function (): void {
    Config::set('vaulter-ai.retention.run_context_seconds', 42);
    $ctx = (new TextCommandFixture($this->app))->context;
    $runs = app(Runs::class);
    $db = app(OfficeDatabase::class);
    $id = $runs->createOrFind($ctx, 'agentools', 'legacy', '1', ['text' => 'private'])->runId;
    $runs->recordStep($ctx, $id, OfficeOperation::Read, 'finished', compactResult: ['text' => 'private']);
    $run = $db->query('ai_runs')->where('run_id', $id);
    $until = $this->fixedClock->now()->modify('+42 seconds');
    expect($db->parseUtcTimestamp((clone $run)->value('context_until'))?->getTimestamp())->toBe($until->getTimestamp());
    $run->update(['context_until' => null]);
    $db->query('ai_run_inputs')->update(['expires_at' => $db->utcTimestamp($this->fixedClock->now()->modify('+1 day'))]);
    $this->fixedClock->advanceSeconds(43);

    $this->artisan('office:prune-data --dry-run')->expectsOutput('Run deadlines to backfill: 1')
        ->expectsOutput('Expired run contexts: 1')->assertSuccessful();
    expect((clone $run)->value('context_until'))->toBeNull()
        ->and($runs->find($ctx, $id)->input)->toBe(['text' => 'private'])
        ->and($db->query('ai_run_steps')->value('encrypted_compact_result'))->not->toBeNull();
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($db->parseUtcTimestamp((clone $run)->value('context_until'))?->getTimestamp())->toBe($until->getTimestamp())
        ->and((clone $run)->value('context_pruned_at'))->not->toBeNull()
        ->and($db->query('ai_run_inputs')->count())->toBe(0)
        ->and($db->query('ai_run_steps')->value('encrypted_compact_result'))->toBeNull();
});

test('chat erasure defers only unsettled recovery and ledger pruning respects owner receipts', function (string $state): void {
    Bus::fake([ExecuteChatRun::class]);
    Config::set('vaulter-ai.retention.run_ledger_seconds', 60);
    $fixture = new TextCommandFixture($this->app);
    $ctx = $fixture->context;
    $db = app(OfficeDatabase::class);
    $chat = app(ChatWorkspace::class);
    $runs = app(Runs::class);
    $session = $chat->open($ctx);
    $id = $chat->post($ctx, $session, 'one', 'Private text', []);
    $proposal = $fixture->prepare()->proposal_id;
    $plan = app(Proposals::class)->find($ctx, $fixture->node->id, $proposal)->plan;
    $scope = new CommandScope($ctx, $fixture->node->id, 'retention');
    app(OwnerRoutes::class)->bind($scope, $plan);
    $db->query('ai_dispatches')->insert([
        'event_id' => $db->newUuid(), 'proposal_id' => $proposal, 'state' => $state,
        'lease_token' => $state === 'leased' ? $db->newUuid() : null,
        'lease_until' => $state === 'leased' ? $db->utcTimestamp($this->fixedClock->now()->modify('+1 hour')) : null,
    ]);
    $step = $runs->recordStep($ctx, $id, OfficeOperation::Read, 'finished',
        proposalId: $state === 'ready' ? $proposal : null, resumeInput: ['document' => 'private'], compactResult: ['content' => 'private']);
    $db->query('ai_tool_calls')->insert([
        'run_id' => $id, 'step_id' => $step->stepId, 'call_id' => 'call', 'tool_name' => 'office.read',
        'tool_version' => '1', 'input_digest' => $db->binaryLiteral(str_repeat('x', 32)),
        'proposal_id' => $state === 'leased' ? $proposal : null,
    ]);
    $plain = $chat->post($ctx, $session, 'two', 'Other text', []);
    $runs->recordStep($ctx, $plain, OfficeOperation::Read, 'finished', resumeInput: ['x'], compactResult: ['y']);
    $db->query('ai_chat_sessions')->update(['provider_conversation_id' => 'external']);
    expect($chat->deleteSession($ctx, $session)['provider_cleanup_state'])->toBeNull();
    $run = $db->query('ai_runs')->where('run_id', $id);
    $steps = $db->query('ai_run_steps')->where('run_id', $id);
    expect($db->query('ai_runs')->where('cancel_requested', true)->count())->toBe(2)
        ->and($db->query('ai_run_inputs')->count())->toBe(0)
        ->and($db->parseUtcTimestamp((clone $run)->value('context_until'))?->getTimestamp())->toBe($this->fixedClock->now()->getTimestamp());
    foreach (['key_id', 'encrypted_resume_input', 'encrypted_compact_result'] as $column) {
        expect((clone $steps)->value($column))->not->toBeNull()
            ->and($db->query('ai_run_steps')->where('run_id', $plain)->value($column))->toBeNull();
    }

    $run->update(['state' => 'completed']);
    $this->fixedClock->advanceSeconds(61);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect((clone $steps)->value('encrypted_resume_input'))->not->toBeNull();
    if ($state === 'ready') {
        $db->query('ai_dispatches')->update(['state' => 'delivered']);
        app(OwnerRoutes::class)->settle($scope, 'receipt');
        $this->artisan('office:prune-data')->assertSuccessful();
        expect((clone $steps)->value('encrypted_resume_input'))->toBeNull()
            ->and($db->query('ai_owner_routes')->value('receipt_id'))->toBe('receipt');
    }

    Config::set('vaulter-ai.retention.run_context_seconds', 900000);
    $active = $runs->createOrFind($ctx, 'agentools', 'active', '1', [])->runId;
    $this->fixedClock->advanceSeconds(8 * 86400);
    if ($state === 'leased') {
        $this->artisan('office:prune-data')->assertSuccessful();
        expect($run->exists())->toBeTrue()->and((clone $steps)->value('key_id'))->not->toBeNull();
        $db->query('ai_dispatches')->update(['state' => 'exhausted', 'lease_token' => null, 'lease_until' => null]);
    }
    $this->artisan('office:prune-data --dry-run')->expectsOutput('Expired owner routes: 1')->assertSuccessful();
    expect($run->exists())->toBeTrue()->and($db->query('ai_dispatches')->count())->toBe(1);
    $this->artisan('office:prune-data')->assertSuccessful();
    foreach (['ai_run_steps', 'ai_tool_calls', 'ai_dispatches', 'ai_owner_routes'] as $table) {
        expect($db->query($table)->count())->toBe(0);
    }
    expect($run->exists())->toBeFalse()->and($runs->find($ctx, $active)?->state)->toBe('queued');
})->with(['ready', 'leased']);

test('deleting one session preserves a shared run and ledger expiry detaches surviving messages', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    Config::set('vaulter-ai.retention.run_ledger_seconds', 60);
    $ctx = (new TextCommandFixture($this->app))->context;
    $chat = app(ChatWorkspace::class);
    $db = app(OfficeDatabase::class);
    $first = $chat->open($ctx);
    $second = $chat->open($ctx);
    $id = $chat->post($ctx, $first, 'one', 'Shared turn', []);
    $chat->post($ctx, $second, 'two', 'Other turn', []);
    $db->query('ai_chat_messages')->where('session_id', $second)->update(['role' => 'assistant', 'run_id' => $id]);
    $chat->deleteSession($ctx, $first);
    expect($db->query('ai_runs')->where('cancel_requested', true)->exists())->toBeFalse()
        ->and($db->query('ai_run_inputs')->where('run_id', $id)->exists())->toBeTrue();

    $db->query('ai_runs')->where('run_id', $id)->update(['state' => 'completed']);
    $this->fixedClock->advanceSeconds(61);
    $this->artisan('office:prune-data --dry-run')->expectsOutput('Expired terminal runs: 1')->assertSuccessful();
    expect($db->query('ai_chat_messages')->value('run_id'))->toBe($id);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($db->query('ai_runs')->where('run_id', $id)->exists())->toBeFalse()
        ->and($db->query('ai_chat_messages')->whereNull('run_id')->value('session_id'))->toBe($second);
});

test('deleting a chat fails only undispatched pending commits and preserves dispatch recovery', function (?string $state): void {
    Bus::fake();
    $fixture = new TextCommandFixture($this->app);
    $ctx = $fixture->context;
    $db = app(OfficeDatabase::class);
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($ctx);
    $id = $chat->post($ctx, $session, 'one', 'Private text', []);
    $proposal = $fixture->prepare()->proposal_id;
    app(Runs::class)->recordStep($ctx, $id, OfficeOperation::Commit, 'pending', proposalId: $proposal,
        resumeInput: ['private'], compactResult: ['private']);
    $run = $db->query('ai_runs')->where('run_id', $id);
    $run->update(['state' => 'awaiting_approval']);
    if ($state !== null) {
        $plan = app(Proposals::class)->find($ctx, $fixture->node->id, $proposal)->plan;
        app(OwnerRoutes::class)->bind(new CommandScope($ctx, $fixture->node->id, 'pending'), $plan);
        $past = $db->utcTimestamp($this->fixedClock->now()->modify('-2 minutes'));
        $db->query('ai_dispatches')->insert([
            'event_id' => $db->newUuid(), 'proposal_id' => $proposal, 'state' => $state, 'available_at' => $past,
            'lease_token' => $state === 'leased' ? $db->newUuid() : null, 'lease_until' => $state === 'leased' ? $past : null,
        ]);
    }

    $chat->deleteSession($ctx, $session);
    $steps = $db->query('ai_run_steps')->where('run_id', $id);
    expect((clone $run)->value('cancel_requested'))->toBeTruthy();
    if ($state === null) {
        expect((clone $steps)->value('state'))->toBe('failed')
            ->and((clone $steps)->value('encrypted_resume_input'))->toBeNull()
            ->and((clone $steps)->value('encrypted_compact_result'))->toBeNull();
    } else {
        $this->artisan('office:prune-data')->assertSuccessful();
        expect((clone $steps)->value('state'))->toBe('pending')
            ->and((clone $steps)->value('encrypted_resume_input'))->not->toBeNull();
        $this->artisan('office:recover-runs')->assertSuccessful();
        Bus::assertDispatched(DispatchApprovedCommand::class);
        $db->query('ai_dispatches')->update(['state' => $state === 'ready' ? 'delivered' : 'exhausted']);
    }
    $this->artisan('office:prune-data')->assertSuccessful();
    expect((clone $run)->value('context_pruned_at'))->not->toBeNull()
        ->and((clone $steps)->value('key_id'))->toBeNull();
})->with([null, 'ready', 'leased']);

test('erased chat keeps an ambiguous direct commit until the owner records a receipt', function (): void {
    Bus::fake();
    $fixture = new TextCommandFixture($this->app);
    $ctx = $fixture->context;
    $db = app(OfficeDatabase::class);
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($ctx);
    $id = $chat->post($ctx, $session, 'one', 'Private text', []);
    $proposal = $fixture->prepare()->proposal_id;
    $plan = app(Proposals::class)->find($ctx, $fixture->node->id, $proposal)->plan;
    $scope = new CommandScope($ctx, $fixture->node->id, 'direct');
    app(OwnerRoutes::class)->bind($scope, $plan);
    app(Runs::class)->recordStep($ctx, $id, OfficeOperation::Commit, 'dispatched', proposalId: $proposal,
        resumeInput: ['private']);

    $chat->deleteSession($ctx, $session);
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($db->query('ai_run_steps')->value('encrypted_resume_input'))->not->toBeNull();
    app(OwnerRoutes::class)->settle($scope, 'receipt');
    $this->artisan('office:prune-data')->assertSuccessful();
    expect($db->query('ai_run_steps')->value('encrypted_resume_input'))->toBeNull();
});

test('ledger deletion rechecks a live step added after selecting the owner route', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $ctx = $fixture->context;
    $db = app(OfficeDatabase::class);
    $runs = app(Runs::class);
    $proposal = $fixture->prepare()->proposal_id;
    $plan = app(Proposals::class)->find($ctx, $fixture->node->id, $proposal)->plan;
    app(OwnerRoutes::class)->bind(new CommandScope($ctx, $fixture->node->id, 'shared'), $plan);
    $db->query('ai_dispatches')->insert(['event_id' => $db->newUuid(), 'proposal_id' => $proposal, 'state' => 'delivered']);
    $old = $runs->createOrFind($ctx, 'agentools', 'old', '1', [])->runId;
    $runs->recordStep($ctx, $old, OfficeOperation::Read, 'finished', proposalId: $proposal);
    $db->query('ai_runs')->where('run_id', $old)->update(['state' => 'completed']);
    $this->fixedClock->advanceSeconds(100 * 86400);
    $live = $runs->createOrFind($ctx, 'agentools', 'live', '1', [])->runId;
    $inserted = false;
    $selection = $db->query('ai_owner_routes')->select('proposal_id')->toSql();
    $db->connection()->listen(function (QueryExecuted $event) use (&$inserted, $runs, $ctx, $live, $proposal, $selection): void {
        if (! $inserted && str_starts_with($event->sql, $selection)
            && str_contains($event->sql, 'order by')) {
            $inserted = true;
            $runs->recordStep($ctx, $live, OfficeOperation::Read, 'finished', proposalId: $proposal);
        }
    });
    $this->artisan('office:prune-data')->expectsOutput('Expired owner routes: 0')->assertSuccessful();
    expect($db->query('ai_run_steps')->value('run_id'))->toBe($live)
        ->and($db->query('ai_owner_routes')->value('proposal_id'))->toBe($proposal)
        ->and($db->query('ai_dispatches')->value('proposal_id'))->toBe($proposal);
});

test('dry run counts the checkpoint orphaned by the last expired proposal', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $fixture->prepare();
    $db = app(OfficeDatabase::class);
    $db->query('ai_review_backfills')->insert(['tenant_id' => $fixture->context->tenantId]);
    $db->query('ai_read_tokens')->delete();
    $db->query('ai_proposal_payloads')->delete();
    $this->fixedClock->advanceSeconds(8 * 86400);
    $this->artisan('office:prune-data --dry-run')->expectsOutput('Dry run: would prune 2 expired records.')->assertSuccessful();
    expect($db->query('ai_review_backfills')->count())->toBe(1);
    $this->artisan('office:prune-data')->expectsOutput('Pruned 2 expired records.')->assertSuccessful();
    expect($db->query('ai_review_backfills')->count())->toBe(0);
});

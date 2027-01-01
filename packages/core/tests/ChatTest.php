<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Exception\TimeoutException;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vaulter\Ai\AgenTools\AgenToolsOfficeExecutor;
use Vaulter\Ai\Core\Actions\ResolveProposal;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\RunContextResolver;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Jobs\ExecuteChatRun;
use Vaulter\Ai\Core\Jobs\ResumeOfficeRun;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Persistence\ToolCallLedger;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Workspace\ChatEventWakeup;
use Vaulter\Ai\Core\Workspace\ChatTurn;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;
use Vaulter\Ai\Core\Workspace\ExternalDraftRun;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Core\Workspace\RunReport;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

final readonly class ScriptedChatLlm implements LlmPort
{
    public function __construct(private Closure $script) {}

    public function stream(array $messages, array $tools, HostProfile $profile, Closure $cancelled): iterable
    {
        yield from ($this->script)($messages, $tools, $profile);
    }
}

final class ChatTestContext implements CallContextResolver, RunContextResolver
{
    public int $remainingStreamReads = PHP_INT_MAX;

    public function __construct(private readonly CallContext $context) {}

    public function resolve(Request|string $request, ?string $runId = null): ?CallContext
    {
        if (is_string($request)) {
            return $request === $this->context->tenantId ? $this->context : null;
        }
        if ($request->is('office/chat/sessions/*/events') && $this->remainingStreamReads-- <= 0) {
            return null;
        }

        return $request->bearerToken() === 'chat-token' ? $this->context : null;
    }
}

function chatTestProcessLastJob(): FakeJob
{
    $job = new FakeJob;
    app(CallQueuedHandler::class)->call($job, ['command' => serialize(Queue::pushed(ExecuteChatRun::class)->last())]);

    return $job;
}

function chatTestFrames(TestResponse $response): string
{
    expect($response->baseResponse)->toBeInstanceOf(StreamedResponse::class);
    ob_start();
    try {
        ob_start();
        try {
            $response->baseResponse->sendContent();
        } finally {
            ob_end_flush();
        }

        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

function chatTestDisconnectDatabase(): void
{
    foreach (array_keys(Config::get('database.connections', [])) as $name) {
        DB::disconnect($name);
    }
}

function chatTestSecondDocument(TextCommandFixture $fixture): string
{
    return Documents::in($fixture->drive)->create('Second document', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'attrs' => ['blockId' => 'p2'],
            'content' => [['type' => 'text', 'text' => 'Terms from the second document.']],
        ]],
    ])->id;
}

function chatTestDisconnectAfterFirstFrame(TestResponse $response): string
{
    expect($response->baseResponse)->toBeInstanceOf(StreamedResponse::class);
    chatTestDisconnectDatabase();
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $streamer = pcntl_fork();
    expect($streamer)->toBeGreaterThanOrEqual(0);
    if ($streamer === 0) {
        fclose($client);
        ob_start(static function (string $bytes) use ($server): string {
            fwrite($server, $bytes);

            return '';
        });
        $response->baseResponse->sendContent();
        exit(0);
    }
    fclose($server);
    stream_set_timeout($client, 5);
    try {
        $frame = '';
        while (($line = fgets($client)) !== false) {
            if ($frame === '' && ! str_starts_with($line, 'id: ')) {
                continue;
            }
            $frame .= $line;
            if ($line === "\n") {
                return $frame;
            }
        }
        throw new RuntimeException('The SSE connection did not deliver its first event.');
    } finally {
        fclose($client);
        if (pcntl_waitpid($streamer, $status, WNOHANG) === 0) {
            posix_kill($streamer, SIGKILL);
            pcntl_waitpid($streamer, $status);
        }
    }
}

test('chat accepts a message and schedules its durable run only after commit', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $fixture->authorizeHttp();
    $this->withToken('scenario-test-token');
    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($fixture->context);
    $url = '/office/chat/sessions/'.$session;
    $input = ['message_id' => 'client-message', 'content' => 'Read the contract', 'resource_ids' => [$fixture->node->id]];

    $runId = $this->postJson($url.'/messages', $input)->assertAccepted()->json('data.run_id');
    $this->postJson($url.'/messages', $input)->assertAccepted()->assertJsonPath('data.run_id', $runId);
    $this->postJson($url.'/messages', [...$input, 'content' => 'Change the contract'])->assertConflict();
    $this->postJson($url.'/messages', [...$input, 'content' => $input['content'].' '])->assertConflict();
    $this->getJson($url)->assertOk()->assertJsonPath('data.messages.0.content', $input['content']);

    $db = $this->app->make(OfficeDatabase::class);
    expect($db->query('ai_runs')->count())->toBe(1)
        ->and($db->query('ai_chat_messages')->count())->toBe(1)
        ->and($db->decodeBinary($db->query('ai_chat_messages')->value('encrypted_body')))->not->toContain($input['content']);
    Bus::assertDispatched(ExecuteChatRun::class, fn (ExecuteChatRun $job): bool => $job->runId === $runId);

    expect(fn () => $db->transaction(function () use ($fixture, $chat, $session): never {
        $chat->post($fixture->context, $session, 'rolled-back', 'Run must roll back', []);
        throw new RuntimeException('roll back the message and its dispatch');
    }, $fixture->context->tenantId))->toThrow(RuntimeException::class, 'roll back the message and its dispatch');
    expect($db->query('ai_runs')->count())->toBe(1)
        ->and($db->query('ai_chat_messages')->count())->toBe(1);
    Bus::assertNotDispatched(ExecuteChatRun::class, fn (ExecuteChatRun $job): bool => $job->runId !== $runId);
});

test('chat replays share one queued job and approval waits resume once on :dataset', function (string $outcome): void {
    Queue::fake([ExecuteChatRun::class, ResumeOfficeRun::class]);
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $context = $fixture->context;
    $proposal = $fixture->prepare();
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($context);
    $post = fn (): string => $chat->post($context, $session, 'approval', 'Edit', [$fixture->node->id]);
    $runId = $post();
    expect($post())->toBe($runId);
    Queue::assertPushed(ExecuteChatRun::class, 1);

    $this->app->instance(RunContextResolver::class, new ChatTestContext($context));
    $input = json_encode(['resource_id' => $fixture->node->id, 'proposal_id' => $proposal->proposal_id, 'digest' => $proposal->digest], JSON_THROW_ON_ERROR);
    $this->app->instance(LlmPort::class, new ScriptedChatLlm(fn () => [['type' => 'toolInputComplete', 'tool' => 'office_commit', 'input' => $input]]));
    expect(chatTestProcessLastJob()->isReleased())->toBeFalse()
        ->and(app(Runs::class)->find($context, $runId)?->state)->toBe('awaiting_approval');
    Queue::assertPushed(ExecuteChatRun::class, 1);

    $this->artisan('office:recover-runs')->assertSuccessful();
    Queue::assertNotPushed(ResumeOfficeRun::class);
    if ($outcome === 'expiry') {
        $this->fixedClock->advanceSeconds(3601);
        $this->artisan('office:recover-runs')->assertSuccessful();
        $this->artisan('office:recover-runs')->assertSuccessful();
        Queue::assertPushed(ResumeOfficeRun::class, 1);
        $this->app->call([Queue::pushed(ResumeOfficeRun::class)->first(), 'handle']);
    } else {
        app(ResolveProposal::class)->resolve(new CommandScope($context, $fixture->node->id, 'reject-edit'),
            $proposal->proposal_id, $proposal->digest, $context, false);
    }
    Queue::assertPushed(ExecuteChatRun::class, 2);
    $post();
    Queue::assertPushed(ExecuteChatRun::class, 2);

    $this->app->instance(LlmPort::class, new ScriptedChatLlm(fn () => [['type' => 'finish']]));
    chatTestProcessLastJob();
    expect(app(Runs::class)->find($context, $runId)?->state)->toBe('completed');
    if ($outcome === 'expiry') {
        expect(app(OfficeDatabase::class)->query('ai_run_steps')->where('run_id', $runId)->value('safe_error'))->toBe('proposal_expired');
    }
})->with(['rejection', 'expiry']);

test('a delayed chat retry suppresses replays only for its tenant and run', function (): void {
    Queue::fake([ExecuteChatRun::class]);
    $context = (new TextCommandFixture($this->app))->context;
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($context);
    $runId = $chat->post($context, $session, 'one', 'Hello', []);
    $this->app->instance(RunContextResolver::class, new ChatTestContext($context));
    $this->app->instance(LlmPort::class, new ScriptedChatLlm(fn () => throw OfficeException::temporarilyUnavailable()));
    chatTestProcessLastJob();
    $chat->post($context, $session, 'one', 'Hello', []);
    Queue::assertPushed(ExecuteChatRun::class, 2);
    expect(Queue::pushed(ExecuteChatRun::class)->last()->delay)->toBe(5);

    $this->fixedClock->advanceSeconds(5);
    $this->app->instance(LlmPort::class, new ScriptedChatLlm(fn () => [['type' => 'finish']]));
    chatTestProcessLastJob();
    expect(app(Runs::class)->find($context, $runId)?->state)->toBe('completed');
    new ExecuteChatRun($context->tenantId, $runId)->dispatchTo(app(Dispatcher::class));
    new ExecuteChatRun('another-tenant', $runId)->dispatchTo(app(Dispatcher::class));
    Queue::assertPushed(ExecuteChatRun::class, 4);
});

test('chat carries completed turns into the next prompt and persists usage before stopping at the profile budget', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $chat = $this->app->make(ChatWorkspace::class);
    $turn = $this->app->make(ChatTurn::class);
    $runs = $this->app->make(Runs::class);
    $context = $fixture->context;
    $session = $chat->open($context);
    $first = $chat->post($context, $session, 'first', 'First question', []);
    $turn->execute($context, $first, new ScriptedChatLlm(function (): iterable {
        yield ['type' => 'textDelta', 'text' => 'First answer'];
        yield ['type' => 'finish'];
    }));

    Config::set('vaulter-ai.profiles.'.$context->profile.'.max_tokens', 10);
    $second = $chat->post($context, $session, 'second', 'Follow-up question', []);
    $turn->execute($context, $second, new ScriptedChatLlm(function (array $messages): iterable {
        expect($messages)->toBe([
            ['role' => 'user', 'content' => 'First question'],
            ['role' => 'assistant', 'content' => 'First answer'],
            ['role' => 'user', 'content' => 'Follow-up question'],
        ]);
        yield ['type' => 'usage', 'inputTokens' => 8, 'outputTokens' => 3];
        throw new LogicException('Chat did not stop at the profile budget.');
    }));

    $steps = $runs->listSteps($context, $second);
    expect($steps)->toHaveCount(1)
        ->and($steps[0]->inputTokens)->toBe(8)
        ->and($steps[0]->outputTokens)->toBe(3)
        ->and($runs->find($context, $second)?->state)->toBe('rejected')
        ->and(array_column($chat->events($context, $session, 0), 'data'))->toContain([
            'run_id' => $second, 'state' => 'rejected', 'error' => 'budget_exceeded',
        ]);
});

test('chat cancels a leased turn, retries once per failed run and paginates events through JSON', function (bool $sendFinish): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $fixture->authorizeHttp();
    $this->withToken('scenario-test-token');
    $context = $fixture->context;
    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($context);
    $otherSession = $chat->open($context);
    $runId = $chat->post($context, $session, 'm1', 'Please continue', []);
    $url = '/office/chat/sessions/'.$session;
    $this->postJson('/office/chat/sessions/'.$otherSession.'/runs/'.$runId.'/cancel')->assertNotFound();
    $this->getJson('/office/chat/sessions')->assertOk()->assertJsonCount(2, 'data.sessions');
    $this->app->make(ChatTurn::class)->execute($context, $runId, new ScriptedChatLlm(function () use ($url, $runId, $sendFinish): iterable {
        yield ['type' => 'textDelta', 'text' => 'pending'];
        $this->postJson($url.'/runs/'.$runId.'/cancel')->assertAccepted()->assertJsonPath('data.state', 'cancelling');
        if ($sendFinish) {
            yield ['type' => 'finish'];
        }
    }));

    $this->getJson($url.'/events')->assertOk()
        ->assertJsonPath('data.0.data.state', 'cancelled')
        ->assertJsonPath('next_cursor', 1);
    $this->getJson($url.'/events?cursor=1')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($url.'/runs/'.$runId.'/cancel')->assertOk()->assertJsonPath('data.state', 'cancelled');
    $retry = $this->postJson($url.'/runs/'.$runId.'/retry')->assertAccepted()->json('data.run_id');
    expect($retry)->toBeString()->not->toBe($runId);
    $this->postJson($url.'/runs/'.$runId.'/retry')->assertAccepted()->assertJsonPath('data.run_id', $retry);
    Bus::assertDispatchedTimes(ExecuteChatRun::class, 2);
    $this->postJson($url.'/archive')->assertOk()->assertJsonPath('data.state', 'archived');
    $this->postJson($url.'/messages', ['message_id' => 'm2', 'content' => 'archived'])->assertConflict();
})->with([false, true]);

test('chat reads cancellation from the writer with the run owner scope', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $db = $this->app->make(OfficeDatabase::class);
    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($context);
    $run = $chat->post($context, $session, 'm1', 'Please continue', []);
    expect($chat->cancel($context, $session, $run))->toBe('cancelled');
    $cancelled = $chat->show($context, $session);
    expect($cancelled['runs'][0]['state'])->toBe('cancelled')
        ->and($chat->events($context, $session, $cancelled['last_seq']))->toBe([]);

    $connection = $db->connection();
    $transactions = 0;
    $connection->getEventDispatcher()?->listen(TransactionBeginning::class, static function (TransactionBeginning $event) use ($connection, &$transactions): void {
        if ($event->connection === $connection) {
            $transactions++;
        }
    });

    $otherSubject = new CallContext($context->tenantId, $context->projectScope, 'user/other');
    expect($chat->cancellationRequested($context, $run))->toBeTrue()
        ->and($chat->cancellationRequested($otherSubject, $run))->toBeFalse()
        ->and($transactions)->toBe($db->driver() === 'pgsql' ? 2 : 0);
});

test('office recovery queues expired leases and resumes a persisted AgenTools scenario', function (): void {
    Bus::fake([DispatchApprovedCommand::class, ExecuteChatRun::class, ResumeOfficeRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $policy = $this->app->make(HostPolicy::class);
    $runs = $this->app->make(Runs::class);
    $db = $this->app->make(OfficeDatabase::class);
    $profile = $policy->profile($context);
    $input = ['profile' => $profile->name, 'executor' => 'agentools',
        'scenario' => ['spec_rev' => 'v1', 'scenario_id' => 'resume-test', 'steps' => []], 'scenario_context' => []];
    $expired = $runs->createOrFind($context, 'agentools', 'expired', $profile->revision, $input, workerManaged: true);
    $live = $runs->createOrFind($context, 'agentools', 'live', $profile->revision, $input, workerManaged: true);
    $oldLease = $runs->claimLease($context, $expired->runId);
    $liveLease = $runs->claimLease($context, $live->runId);
    $stamp = $db->utcTimestamp($db->clockNow($this->fixedClock)->modify('-1 second'));
    $db->query('ai_runs')->where('run_id', $expired->runId)
        ->update(['lease_until' => $stamp]);

    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($context);
    $chatRun = $chat->post($context, $session, 'recovery-tool', 'Read a block', [$fixture->node->id]);
    $chatLease = $runs->claimLease($context, $chatRun);
    $ledger = $this->app->make(ToolCallLedger::class);
    $read = json_encode(['resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']], JSON_THROW_ON_ERROR);
    $call = $db->transaction(fn (): array => $ledger->request($context, $chatRun, (string) $chatLease, 1, OfficeOperation::Read, $read), $context->tenantId);
    expect($ledger->claim($context, $chatRun, (string) $chatLease, $call['id']))->not->toBeNull();
    $db->query('ai_tool_calls')->where('call_id', $call['id'])->update(['lease_until' => $stamp]);

    $proposal = $fixture->prepare();
    $plan = $this->app->make(Proposals::class)->find($context, $fixture->node->id, $proposal->proposal_id)?->plan;
    expect($plan)->not->toBeNull();
    $this->app->make(OwnerRoutes::class)->bind(new CommandScope($context, $fixture->node->id, 'recover-dispatch'), $plan);
    $db->query('ai_dispatches')->insert([
        'event_id' => $db->newUuid(), 'proposal_id' => $proposal->proposal_id, 'state' => 'leased',
        'attempts' => 1, 'lease_token' => $db->newUuid(), 'lease_until' => $stamp,
    ]);

    $this->artisan('office:recover-runs')->assertSuccessful();
    Bus::assertDispatched(ResumeOfficeRun::class, fn (ResumeOfficeRun $job): bool => $job->runId === $expired->runId);
    Bus::assertNotDispatched(ResumeOfficeRun::class, fn (ResumeOfficeRun $job): bool => $job->runId === $live->runId);
    Bus::assertDispatched(DispatchApprovedCommand::class, fn (DispatchApprovedCommand $job): bool => $job->proposalId === $proposal->proposal_id);
    expect($runs->find($context, $live->runId)?->leaseToken)->toBe($liveLease)
        ->and($runs->find($context, $expired->runId)?->leaseToken)->toBeNull()
        ->and($runs->finishRun($context, $expired->runId, (string) $oldLease, 'completed'))->toBeFalse()
        ->and($db->query('ai_tool_calls')->where('call_id', $call['id'])->value('lease_token'))->toBeNull()
        ->and($db->query('ai_tool_calls')->where('call_id', $call['id'])->value('state'))->toBe('dispatched')
        ->and($db->query('ai_dispatches')->where('proposal_id', $proposal->proposal_id)->value('state'))->toBe('ready');

    $registry = new OfficeRegistry;
    $registry->registerExecutor($this->app->make(AgenToolsOfficeExecutor::class));
    $job = new ResumeOfficeRun($context->tenantId, $expired->runId);
    $job->handle($runs, $policy, $registry, $this->app->make(Dispatcher::class), new ChatTestContext($context));
    expect($runs->find($context, $expired->runId)?->state)->toBe('completed');
});

test('office prune deletes expired session contents and inputs while preserving live data', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $db = $this->app->make(OfficeDatabase::class);
    $chat = $this->app->make(ChatWorkspace::class);
    $expired = $chat->open($context);
    $live = $chat->open($context);
    $run = $chat->post($context, $expired, 'old', 'Expired message', []);
    $chat->append($context, $expired, $run, 'assistant.delta', ['text' => 'expired events'], []);
    $stamp = $db->utcTimestamp($db->clockNow($this->fixedClock)->modify('-1 second'));
    $db->query('ai_chat_sessions')->where('session_id', $expired)->update([
        'created_at' => $db->utcTimestamp($db->clockNow($this->fixedClock)->modify('-2 seconds')),
        'retention_until' => $stamp,
    ]);
    $db->query('ai_run_inputs')->where('run_id', $run)->update(['expires_at' => $stamp]);

    $this->artisan('office:prune-data')->assertSuccessful();
    expect($db->query('ai_chat_sessions')->pluck('session_id')->all())->toBe([$live])
        ->and($db->query('ai_chat_messages')->count())->toBe(0)
        ->and($db->query('ai_chat_events')->count())->toBe(0)
        ->and($db->query('ai_run_inputs')->where('run_id', $run)->exists())->toBeFalse()
        ->and($db->query('ai_runs')->where('run_id', $run)->exists())->toBeTrue();
});

test('PostgreSQL chat wakeups are session-specific and delivered only after commit', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $db = $this->app->make(OfficeDatabase::class);
    if ($db->driver() !== 'pgsql') {
        expect($db->driver())->toBe('sqlite');

        return;
    }
    $chat = $this->app->make(ChatWorkspace::class);
    $wakeup = $this->app->make(ChatEventWakeup::class);
    $session = $chat->open($context);
    $otherSession = $chat->open($context);
    $wait = $wakeup->subscribe($session);
    $queries = 0;
    $db->connection()->listen(static function () use (&$queries): void {
        $queries++;
    });
    expect($wait(10))->toBeFalse()->and($queries)->toBe(0);
    $chat->append($context, $otherSession, null, 'assistant.delta', ['text' => 'other'], []);
    expect($wait(10))->toBeFalse();
    $db->transaction(function () use ($context, $chat, $session, $wait): void {
        $chat->append($context, $session, null, 'assistant.delta', ['text' => 'new event'], []);
        expect($wait(10))->toBeFalse();
    }, $context->tenantId);
    expect($wait(1000))->toBeTrue();
});

test('Centrifugo delivers a wakeup without falling back to SQLite polling', function (): void {
    $url = getenv('VAULTER_AI_TEST_CENTRIFUGO_URL');
    if ($url === false) {
        expect($this->app->make(ChatEventWakeup::class))->toBeInstanceOf(ChatEventWakeup::class);

        return;
    }
    Config::set('vaulter-ai.chat.centrifugo', [
        'url' => $url,
        'api_key' => 'f05-test-http-key',
        'token_secret' => 'f05-test-signing-secret-at-least-thirty-two-bytes',
    ]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $db = $this->app->make(OfficeDatabase::class);
    expect($db->driver())->toBe('sqlite');
    $chat = $this->app->make(ChatWorkspace::class);
    $wakeup = $this->app->make(ChatEventWakeup::class);
    $session = $chat->open($context);
    $wait = $wakeup->subscribe($session);
    expect($wait(10))->toBeFalse();
    $db->transaction(function () use ($context, $chat, $session, $wait): void {
        $chat->append($context, $session, null, 'assistant.delta', ['text' => 'Wake after commit'], []);
        expect($wait(10))->toBeFalse();
    }, $context->tenantId);
    expect($wait(1000))->toBeTrue();
});

test('chat never exposes protected frames on reconnect and keeps the cursor across hidden frames', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $context = new ChatTestContext($fixture->context);
    $this->app->instance(CallContextResolver::class, $context);
    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($fixture->context);
    $path = '/office/chat/sessions/'.$session;
    $scope = [$fixture->node->id];

    expect(fn () => $chat->append($fixture->context, $session, null, 'invalid', [], $scope))->toThrow(QueryException::class);
    expect($chat->append($fixture->context, $session, null, 'assistant.delta', ['text' => 'redact this sentence'], $scope))->toBe(1);
    expect($chat->append($fixture->context, $session, null, 'assistant.delta', ['text' => 'public'], []))->toBe(2);
    $this->get($path.'/events')->assertUnauthorized();
    $this->withToken('chat-token')->get($path.'/events?cursor=-1')->assertBadRequest();
    $this->get($path.'/events?cursor=3')->assertGone();

    $context->remainingStreamReads = 2;
    $response = $this->get($path.'/events?cursor=1', ['Last-Event-ID' => '0'])->assertOk()
        ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8')
        ->assertHeader('X-Accel-Buffering', 'no')
        ->assertHeader('Content-Encoding', 'identity');
    foreach (['private', 'no-cache', 'no-store', 'no-transform'] as $directive) {
        expect($response->headers->hasCacheControlDirective($directive))->toBeTrue();
    }
    expect(chatTestFrames($response))->toContain("id: 1\nevent: assistant.delta", 'redact this sentence');

    $fixture->revoke();
    $context->remainingStreamReads = 2;
    $replay = chatTestFrames($this->get($path.'/events', ['Last-Event-ID' => '0'])->assertOk());
    expect($replay)->toContain("id: 1\nevent: hidden\ndata: {}\n\n", "id: 2\nevent: assistant.delta", 'public')
        ->not->toContain('redact this sentence');

    $context->remainingStreamReads = 2;
    $tail = chatTestFrames($this->get($path.'/events?cursor=1')->assertOk());
    expect($tail)->toContain('id: 2')->not->toContain('id: 1');
    $other = new CallContext($fixture->context->tenantId, $fixture->context->projectScope, $fixture->context->effectiveSubject.'-other');
    $this->app->instance(CallContextResolver::class, new ChatTestContext($other));
    $this->getJson($path)->assertNotFound();
});

test('chat passes live and restored tool arguments alongside each read result', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $chat = $this->app->make(ChatWorkspace::class);
    $turn = $this->app->make(ChatTurn::class);
    $scope = [$fixture->node->id, chatTestSecondDocument($fixture)];
    $session = $chat->open($context);
    $runId = $chat->post($context, $session, 'read-both', 'Read both documents', $scope);
    $inputs = [
        ['resource_id' => $scope[0], 'selector' => ['kind' => 'text_block', 'block_id' => 'p71']],
        ['resource_id' => $scope[1], 'selector' => ['kind' => 'text_block', 'block_id' => 'p2']],
    ];
    $liveMessages = [];
    $first = new ScriptedChatLlm(function (array $messages) use ($inputs, &$liveMessages): iterable {
        $index = count($messages) - 1;
        if (isset($inputs[$index])) {
            yield ['type' => 'toolInputComplete', 'tool' => 'office_read', 'input' => json_encode($inputs[$index], JSON_THROW_ON_ERROR)];

            return;
        }

        // Simulate a provider disconnect after both read results have reached the model.
        $liveMessages = array_slice($messages, 1);
    });

    expect($turn->execute($context, $runId, $first))->toBe(5);
    expect(app(OfficeDatabase::class)->query('ai_runs')->where('run_id', $runId)->value('generation_attempts'))->toBe(1);
    $this->fixedClock->advanceSeconds(5);
    $this->app->forgetInstance(ChatTurn::class);
    $resumed = new ScriptedChatLlm(function (array $messages) use ($inputs, $liveMessages): iterable {
        $restoredMessages = array_slice($messages, 1);
        expect($restoredMessages)->toHaveCount(2)
            ->and(array_column($restoredMessages, 'call_id'))->toBe(array_column($liveMessages, 'call_id'))
            ->and($restoredMessages[0]['call_id'])->not->toBe($restoredMessages[1]['call_id']);
        foreach (['Human terms.', 'Terms from the second document.'] as $index => $text) {
            $arguments = json_encode($inputs[$index], JSON_THROW_ON_ERROR);
            expect(json_encode($liveMessages[$index]['arguments'] ?? null, JSON_THROW_ON_ERROR))->toBe($arguments)
                ->and(json_encode($restoredMessages[$index]['arguments'] ?? null, JSON_THROW_ON_ERROR))->toBe($arguments)
                ->and($restoredMessages[$index]['response'])->toBe($liveMessages[$index]['response'])
                ->and(json_encode($restoredMessages[$index]['response']['result']['data'], JSON_THROW_ON_ERROR))->toContain($text);
        }

        yield ['type' => 'finish'];
    });

    expect($this->app->make(ChatTurn::class)->execute($context, $runId, $resumed))->toBeNull()
        ->and($this->app->make(Runs::class)->find($context, $runId)?->state)->toBe('completed');
});

test('chat generic run visibility excludes saved reads after revocation and for other subjects', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $chat = $this->app->make(ChatWorkspace::class);
    $directory = $this->app->make(ResourceDirectory::class);
    $secondId = chatTestSecondDocument($fixture);
    $session = $chat->open($context);
    $runId = $chat->post($context, $session, 'read-one', 'Read the first document', [$fixture->node->id, $secondId]);
    $input = json_encode(['resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p71']], JSON_THROW_ON_ERROR);
    $llm = new ScriptedChatLlm(function (array $messages) use ($input): iterable {
        if (count($messages) === 1) {
            yield ['type' => 'toolInputComplete', 'tool' => 'office_read', 'input' => $input];

            return;
        }

        expect($messages[1]['response']['ok'])->toBeTrue();
        yield ['type' => 'finish'];
    });
    expect($this->app->make(ChatTurn::class)->execute($context, $runId, $llm))->toBeNull()
        ->and($chat->events($context, $session, 0))->not->toBeEmpty();

    $fixture->drive->access()->grant($fixture->node->id, new GrantInput(Subject::ofModel($fixture->actor), RoleRegistry::READER));
    $fixture->revoke();
    expect($directory->findAccessible($context, $fixture->node->id, 'view'))->not->toBeNull()
        ->and($directory->findAccessible($context, $secondId, 'view'))->toBeNull()
        ->and(array_column($chat->events($context, $session, 0), 'type'))->toBe(['hidden', 'hidden']);

    $reader = TestActor::query()->create(['name' => 'Reader', 'email' => 'chat-run-reader@example.test']);
    $fixture->drive->access()->grant($fixture->node->id, new GrantInput(Subject::ofModel($reader), RoleRegistry::READER));
    $other = new CallContext($context->tenantId, $context->projectScope, 'user/'.$reader->getKey(), driveId: $context->driveId, actor: $reader);
    expect($directory->findAccessible($other, $fixture->node->id, 'view'))->not->toBeNull();

    $statuses = [];
    foreach ([$context, $other] as $viewer) {
        $this->app->instance(CallContextResolver::class, new ChatTestContext($viewer));
        $response = $this->withToken('chat-token')->getJson('/office/runs/'.$runId);
        $statuses[] = [$response->status(), $response->json('error.code')];
    }
    expect($statuses)->toBe([[404, 'resource_unavailable'], [404, 'resource_unavailable']]);
});

test('chat rejects incomplete tool JSON before recording a call or writing to the owner', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $chat = $this->app->make(ChatWorkspace::class);
    $db = $this->app->make(OfficeDatabase::class);
    $session = $chat->open($fixture->context);
    $runId = $chat->post($fixture->context, $session, 'm1', 'Edit this resource', [$fixture->node->id]);
    $llm = new ScriptedChatLlm(fn () => [[
        'type' => 'toolInputComplete', 'tool' => 'office_commit', 'input' => '{"resource_id":',
    ]]);
    $this->app->instance(LlmPort::class, $llm);
    $this->app->instance(RunContextResolver::class, new ChatTestContext($fixture->context));
    $this->app->call([new ExecuteChatRun($fixture->context->tenantId, $runId), 'handle']);

    expect($db->query('ai_tool_calls')->count())->toBe(0)
        ->and($db->query('ai_run_steps')->count())->toBe(0)
        ->and($db->query('ai_owner_routes')->count())->toBe(0)
        ->and($chat->events($fixture->context, $session, 0)[0]['data']['error'])->toBe('invalid_input');
});

test('Octane receives the chat cursor frames as a generator with no buffering', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $fixture->authorizeHttp();
    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($fixture->context);
    $chat->append($fixture->context, $session, null, 'assistant.delta', ['text' => 'streamed'], []);

    $original = $_SERVER['LARAVEL_OCTANE'] ?? null;
    $_SERVER['LARAVEL_OCTANE'] = '1';
    try {
        $response = $this->withToken('scenario-test-token')->get('/office/chat/sessions/'.$session.'/events')
            ->assertOk()->assertHeader('X-Accel-Buffering', 'no');
        $callback = $response->baseResponse->getCallback();
        expect((new ReflectionFunction($callback))->isGenerator())->toBeTrue();
        $frames = $callback();
        expect($frames->current())->toBe(": connected\n\n");
        $frames->next();
        expect($frames->current())->toContain("id: 1\nevent: assistant.delta", 'streamed');
    } finally {
        if ($original === null) {
            unset($_SERVER['LARAVEL_OCTANE']);
        } else {
            $_SERVER['LARAVEL_OCTANE'] = $original;
        }
    }
});

test('chat ledger fences stale workers and distinguishes separate calls with identical arguments', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $chat = $this->app->make(ChatWorkspace::class);
    $db = $this->app->make(OfficeDatabase::class);
    $runs = $this->app->make(Runs::class);
    $ledger = $this->app->make(ToolCallLedger::class);
    $context = $fixture->context;
    $session = $chat->open($context);
    $runId = $chat->post($context, $session, 'm1', 'Read a paragraph', [$fixture->node->id]);
    $input = ['resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']];
    $register = fn (string $lease, int $ordinal, array $input): array => $db->transaction(
        fn () => $ledger->request($context, $runId, $lease, $ordinal, OfficeOperation::Read, json_encode($input, JSON_THROW_ON_ERROR)),
        $context->tenantId,
    );
    $firstRunLease = $runs->claimLease($context, $runId, 90);
    $first = $register($firstRunLease, 1, $input);
    $replay = $register($firstRunLease, 1, array_reverse($input, true));
    $second = $register($firstRunLease, 2, $input);
    expect($replay)->toBe(['id' => $first['id'], 'created' => false])
        ->and($second['id'])->not->toBe($first['id']);
    expect(fn () => $register($firstRunLease, 1, [...$input, 'selector' => ['kind' => 'text_block', 'block_id' => 'p71']]))
        ->toThrow(OfficeException::class);

    $firstCallLease = $ledger->claim($context, $runId, $firstRunLease, $first['id']);
    expect($firstCallLease)->not->toBeNull()
        ->and($ledger->claim($context, $runId, $firstRunLease, $first['id']))->toBeNull()
        ->and($ledger->claim($context, $runId, $firstRunLease, $second['id']))->not->toBeNull();
    $this->fixedClock->advanceSeconds(91);
    $currentRunLease = $runs->claimLease($context, $runId, 90);
    $currentCallLease = $ledger->claim($context, $runId, $currentRunLease, $first['id']);
    expect($currentCallLease)->not->toBeNull()->not->toBe($firstCallLease);
    $settle = fn (string $lease) => $db->transaction(
        fn () => $ledger->transition($context, $runId, $currentRunLease, $first['id'], $lease, 'verified', null, null),
        $context->tenantId,
    );
    expect(fn () => $settle($firstCallLease))->toThrow(OfficeException::class);
    $settle($currentCallLease);
    expect($db->query('ai_tool_calls')->where('call_id', $first['id'])->value('state'))->toBe('verified');
});

test('office commit rejects a subagent without an approved P/Q before calling its owner', function (): void {
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $proposal = $fixture->prepare();
    $context = $fixture->context;
    $subagent = new CallContext(
        $context->tenantId, $context->projectScope, $context->effectiveSubject, $context->profile,
        $context->policyRevision, $context->driveId, $context->actor, ['office_subagent' => true],
    );
    $this->app->instance(CallContextResolver::class, new ChatTestContext($subagent));
    $this->withToken('chat-token')->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1, 'operation' => 'office.commit',
        'input' => ['resource_id' => $fixture->node->id] + $fixture->commitInput($proposal),
    ])->assertForbidden()->assertJsonPath('error.code', 'approval_required');
    $this->postJson('/office/proposals/'.$proposal->proposal_id.'/decision', [
        'digest' => $proposal->digest, 'approved' => true,
    ])->assertNotFound();

    expect($this->app->make(OfficeDatabase::class)->query('ai_owner_routes')->count())->toBe(0)
        ->and($this->app->make(VaulterDatabase::class)->connection()->table('v_ai_text_commands')->count())->toBe(0);
});

test('chat resumes a pending tool using the command bound by the human decision', function (): void {
    Bus::fake([ExecuteChatRun::class, DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $context = $fixture->context;
    $proposal = $fixture->prepare();
    $chat = $this->app->make(ChatWorkspace::class);
    $db = $this->app->make(OfficeDatabase::class);
    $turn = $this->app->make(ChatTurn::class);
    $session = $chat->open($context);
    $runId = $chat->post($context, $session, 'approval-turn', 'Request an edit', [$fixture->node->id]);
    $input = json_encode(['resource_id' => $fixture->node->id, 'proposal_id' => $proposal->proposal_id, 'digest' => $proposal->digest], JSON_THROW_ON_ERROR);
    $llm = new ScriptedChatLlm(fn () => [['type' => 'toolInputComplete', 'tool' => 'office_commit', 'input' => $input]]);

    Config::set('vaulter-ai.chat.max_generation_attempts', 1);
    for ($delivery = 0; $delivery < 3; $delivery++) {
        expect($turn->execute($context, $runId, $llm))->toBeNull()
            ->and($db->query('ai_runs')->where('run_id', $runId)->value('generation_attempts'))->toBe(1);
    }
    expect(array_column($chat->events($context, $session, 0), 'type'))->toBe(['tool.requested', 'approval.required'])
        ->and($db->query('ai_tool_calls')->value('state'))->toBe('awaiting_approval')
        ->and($db->query('ai_owner_routes')->count())->toBe(0);

    $won = $this->app->make(ResolveProposal::class)->resolve(
        new CommandScope($context, $fixture->node->id, 'human-approved-command'),
        $proposal->proposal_id, $proposal->digest, $context, true,
    );
    expect($won)->toBeTrue();
    $afterApproval = new ScriptedChatLlm(function (array $messages): iterable {
        expect($messages[1]['response']['result']['command_id'])->toBe('human-approved-command');
        yield ['type' => 'finish'];
    });
    expect($turn->execute($context, $runId, $afterApproval))->toBeNull()
        ->and($db->query('ai_tool_calls')->count())->toBe(1)
        ->and($db->query('ai_tool_calls')->value('command_id'))->toBe('human-approved-command')
        ->and($db->query('ai_tool_calls')->value('state'))->toBe('verified');
});

test('chat recovers when a human decision binds the proposal route concurrently with standalone commit', function (): void {
    Bus::fake([ExecuteChatRun::class, DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $context = $fixture->context;
    $proposal = $fixture->prepare();
    $chat = $this->app->make(ChatWorkspace::class);
    $db = $this->app->make(OfficeDatabase::class);
    $turn = $this->app->make(ChatTurn::class);
    $resolve = $this->app->make(ResolveProposal::class);
    $session = $chat->open($context);
    $runId = $chat->post($context, $session, 'concurrent-approval-turn', 'Request an edit', [$fixture->node->id]);
    $input = json_encode(['resource_id' => $fixture->node->id, 'proposal_id' => $proposal->proposal_id, 'digest' => $proposal->digest], JSON_THROW_ON_ERROR);

    $callsTable = $db->table('ai_tool_calls');
    $armed = true;
    $db->connection()->beforeExecuting(function (string $sql) use ($callsTable, &$armed, $resolve, $context, $fixture, $proposal): void {
        if ($armed && str_starts_with($sql, 'update "'.$callsTable.'"') && str_contains($sql, '"command_id"')) {
            $armed = false;
            $resolve->resolve(
                new CommandScope($context, $fixture->node->id, 'human-concurrent-command'),
                $proposal->proposal_id,
                $proposal->digest,
                $context,
                true,
            );
        }
    });

    $llm = new ScriptedChatLlm(function (array $messages) use ($input): iterable {
        if (count($messages) === 1) {
            yield ['type' => 'toolInputComplete', 'tool' => 'office_commit', 'input' => $input];

            return;
        }
        expect($messages[1]['response']['ok'])->toBeTrue()
            ->and($messages[1]['response']['result']['command_id'])->toBe('human-concurrent-command');
        yield ['type' => 'finish'];
    });

    expect($turn->execute($context, $runId, $llm))->toBeNull()
        ->and($armed)->toBeFalse()
        ->and($db->query('ai_tool_calls')->value('command_id'))->toBe('human-concurrent-command')
        ->and($db->query('ai_tool_calls')->value('state'))->toBe('verified');
});

test('CHAT recovers one receipt and replays a continuous SSE tail after a worker dies following owner commit', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $resolver = new ChatTestContext($context);
    $this->app->instance(CallContextResolver::class, $resolver);
    $this->app->instance(RunContextResolver::class, $resolver);
    $this->withToken('chat-token');

    $proposal = $fixture->prepare();
    $scope = [$fixture->node->id];
    $chat = $this->app->make(ChatWorkspace::class);
    $db = $this->app->make(OfficeDatabase::class);
    $owner = $this->app->make(VaulterDatabase::class)->connection();
    $session = $chat->open($context);
    $path = '/office/chat/sessions/'.$session;
    $message = ['message_id' => 'm1', 'content' => 'Update paragraph 4.2', 'resource_ids' => $scope];
    $runId = $this->postJson($path.'/messages', $message)->assertAccepted()->json('data.run_id');
    $input = json_encode(['resource_id' => $fixture->node->id] + $fixture->commitInput($proposal), JSON_THROW_ON_ERROR);

    $job = new ExecuteChatRun($context->tenantId, $runId);
    $runJob = fn () => $this->app->call([$job, 'handle']);
    $pg = $db->driver() === 'pgsql';
    $armed = true;
    $routesTable = $db->table('ai_owner_routes');
    $db->connection()->beforeExecuting(static function (string $sql) use ($pg, $routesTable, &$armed): void {
        if ($armed && str_starts_with($sql, 'update "'.$routesTable.'" set "receipt_id"')) {
            $armed = false;
            Config::set('vaulter-ai.chat.delta_batch_bytes', 1);
            if ($pg) {
                posix_kill(getmypid(), SIGKILL);
            }
            throw new RuntimeException('Lost connection after owner commit');
        }
    });

    $readFirst = function () use ($resolver, $path, $pg): void {
        $resolver->remainingStreamReads = $pg ? PHP_INT_MAX : 2;
        $response = $this->get($path.'/events')->assertOk();
        $first = $pg ? chatTestDisconnectAfterFirstFrame($response) : chatTestFrames($response);
        expect($first)->toContain("id: 1\nevent: assistant.delta", 'draft delta')->not->toContain('id: 2');
    };
    Config::set('vaulter-ai.chat.delta_batch_bytes', 1);
    if ($pg) {
        chatTestDisconnectDatabase();
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_timeout($parent, 5);
        stream_set_timeout($child, 5);
        $worker = pcntl_fork();
        expect($worker)->toBeGreaterThanOrEqual(0);
        if ($worker === 0) {
            fclose($parent);
            $this->app->instance(LlmPort::class, new ScriptedChatLlm(function (array $_messages, array $tools) use ($child, $input): Generator {
                if (! isset($tools['office_commit'])) {
                    throw new RuntimeException('Commit tool missing from the authorized catalog');
                }
                yield ['type' => 'textDelta', 'text' => 'draft delta'];
                fwrite($child, 'D');
                if (fread($child, 1) !== 'C') {
                    throw new RuntimeException('SSE client missed the delta');
                }
                yield ['type' => 'toolInputComplete', 'tool' => 'office_commit', 'input' => $input, 'providerToolCallId' => 'first-provider-id'];
            }));
            $runJob();
            exit(2);
        }
        fclose($child);
        try {
            expect(fread($parent, 1))->toBe('D');
            $readFirst();
            fwrite($parent, 'C');
            pcntl_waitpid($worker, $status);
            expect(pcntl_wifsignaled($status))->toBeTrue()->and(pcntl_wtermsig($status))->toBe(SIGKILL);
        } finally {
            fclose($parent);
            if (pcntl_waitpid($worker, $status, WNOHANG) === 0) {
                posix_kill($worker, SIGKILL);
                pcntl_waitpid($worker, $status);
            }
            $armed = false;
        }
    } else {
        $this->app->instance(LlmPort::class, new ScriptedChatLlm(function () use ($readFirst, $input): Generator {
            yield ['type' => 'textDelta', 'text' => 'draft delta'];
            $readFirst();
            yield ['type' => 'toolInputComplete', 'tool' => 'office_commit', 'input' => $input, 'providerToolCallId' => 'first-provider-id'];
        }));
        expect($runJob)->toThrow(RuntimeException::class, 'Lost connection after owner commit');
    }

    $receipt = $owner->table('v_ai_text_commands')->value('receipt_id');
    expect($receipt)->toBeString()
        ->and($db->query('ai_owner_routes')->value('receipt_id'))->toBeNull()
        ->and($db->query('ai_tool_calls')->count())->toBe(1)
        ->and($db->query('ai_tool_calls')->value('state'))->toBe('dispatched');
    $this->postJson($path.'/messages', $message)->assertAccepted()->assertJsonPath('data.run_id', $runId);
    $this->fixedClock->advanceSeconds(100);

    $writes = [];
    $statusReads = [];
    $owner->listen(static function ($query) use (&$writes, &$statusReads): void {
        if (str_contains($query->sql, 'v_ai_text_commands')) {
            if (str_starts_with($query->sql, 'select')) {
                $statusReads[] = $query->sql;
            } elseif (str_starts_with($query->sql, 'insert')) {
                $writes[] = $query->sql;
            }
        }
    });
    $generation = 0;
    $this->app->instance(LlmPort::class, new ScriptedChatLlm(function (array $messages) use (&$generation, $receipt, $input): iterable {
        expect($messages[1]['response']['result']['receipt_id'])->toBe($receipt)
            ->and($messages[1]['response']['verification']['result']['outcome'])->toBe('passed');
        if ($generation++ === 0) {
            yield ['type' => 'toolInputComplete', 'tool' => 'office_commit', 'input' => $input,
                'providerToolCallId' => 'new-provider-id', 'replayCallId' => $messages[1]['call_id']];

            return;
        }
        yield ['type' => 'textDelta', 'text' => 'Updated.'];
        yield ['type' => 'finish'];
    }));
    $runJob();
    $runJob();

    $resolver->remainingStreamReads = 2;
    $tail = chatTestFrames($this->get($path.'/events', ['Last-Event-ID' => '1'])->assertOk());
    preg_match_all('/^id: (\d+)$/m', $tail, $ids);
    expect($ids[1])->toBe(['2', '3', '4', '5', '6', '7'])
        ->and($tail)->toContain('tool.requested', 'tool.committed', 'tool.verified', 'assistant.interrupted', 'run.finished', $receipt)
        ->not->toContain('draft delta', 'first-provider-id', 'new-provider-id')
        ->and($db->query('ai_runs')->count())->toBe(1)
        ->and($db->query('ai_runs')->value('state'))->toBe('completed')
        ->and($db->query('ai_tool_calls')->count())->toBe(1)
        ->and($db->query('ai_tool_calls')->value('state'))->toBe('verified')
        ->and($db->query('ai_tool_calls')->value('receipt_id'))->toBe($receipt)
        ->and($owner->table('v_ai_text_commands')->count())->toBe(1)
        ->and($owner->table('v_outbox')->where('type', 'office.text_command_committed')->count())->toBe(1)
        ->and($statusReads)->not->toBeEmpty()
        ->and($writes)->toBeEmpty();

    $fixture->revoke();
    $resolver->remainingStreamReads = 2;
    $hidden = chatTestFrames($this->get($path.'/events', ['Last-Event-ID' => '0'])->assertOk());
    expect(substr_count($hidden, 'event: hidden'))->toBe(7);
    expect($hidden)->not->toContain($receipt, 'draft delta', 'Updated.');
});

test('PostgreSQL serializes two chat writers on one row while a writer in another session commits', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $chat = $this->app->make(ChatWorkspace::class);
    $db = $this->app->make(OfficeDatabase::class);
    $firstSession = $chat->open($context);
    $secondSession = $chat->open($context);
    chatTestDisconnectDatabase();

    [$firstParent, $firstChild] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    [$secondParent, $secondChild] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_timeout($firstParent, 10);
    stream_set_timeout($secondParent, 10);
    stream_set_timeout($firstChild, 10);
    $append = fn (string $session, string $text): int => $chat->append($context, $session, null, 'assistant.delta', ['text' => $text], []);
    $first = pcntl_fork();
    expect($first)->toBeGreaterThanOrEqual(0);
    if ($first === 0) {
        fclose($firstParent);
        fclose($secondParent);
        fclose($secondChild);
        $db->transaction(function () use ($db, $append, $firstSession, $firstChild): void {
            $seq = $append($firstSession, 'first');
            fwrite($firstChild, $db->connection()->scalar('select pg_backend_pid()').':'.$seq."\n");
            if (fread($firstChild, 1) !== 'C') {
                throw new RuntimeException('First session was not released');
            }
        }, $context->tenantId);
        fwrite($firstChild, "committed\n");
        posix_kill(getmypid(), SIGKILL);
    }
    fclose($firstChild);
    $children = [$first];
    try {
        [$firstPid, $firstSeq] = explode(':', trim(fgets($firstParent)));
        expect($firstSeq)->toBe('1');
        $second = pcntl_fork();
        expect($second)->toBeGreaterThanOrEqual(0);
        if ($second === 0) {
            fclose($firstParent);
            fclose($secondParent);
            fwrite($secondChild, $db->connection()->scalar('select pg_backend_pid()')."\n");
            fwrite($secondChild, $append($firstSession, 'second')."\n");
            posix_kill(getmypid(), SIGKILL);
        }
        $children[] = $second;
        fclose($secondChild);
        $secondPid = (int) fgets($secondParent);
        $deadline = microtime(true) + 5;
        do {
            $blocked = $db->connection()->scalar('select ? = any(pg_blocking_pids(?))', [(int) $firstPid, $secondPid]);
            if ($blocked) {
                break;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        expect($blocked)->toBeTrue();
        expect($chat->events($context, $firstSession, 0))->toBeEmpty();
        $db->transaction(function () use ($db, $append, $secondSession): void {
            $db->connection()->statement("SET LOCAL lock_timeout = '1s'");
            expect($append($secondSession, 'independent'))->toBe(1);
        }, $context->tenantId);
        expect($chat->events($context, $secondSession, 0)[0]['data']['text'])->toBe('independent');
        fwrite($firstParent, 'C');
        expect(trim(fgets($firstParent)))->toBe('committed');
        expect(trim(fgets($secondParent)))->toBe('2');
        $events = $chat->events($context, $firstSession, 0);
        expect(array_column($events, 'seq'))->toBe([1, 2])
            ->and(array_column(array_column($events, 'data'), 'text'))->toBe(['first', 'second']);
    } finally {
        fclose($firstParent);
        fclose($secondParent);
        if (is_resource($secondChild)) {
            fclose($secondChild);
        }
        foreach ($children as $pid) {
            if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }
})->group('engine:pgsql');

test('chat refuses a retention, cursor, resource list or selection outside its bounds', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $fixture->authorizeHttp();
    $this->withToken('scenario-test-token');
    foreach ([0, 604801, '3600'] as $retention) {
        $this->postJson('/office/chat/sessions', ['retention_seconds' => $retention])->assertBadRequest();
    }
    $this->postJson('/office/chat/sessions', ['retention_seconds' => 604800])->assertCreated();

    $url = '/office/chat/sessions/'.$this->app->make(ChatWorkspace::class)->open($fixture->context);
    $message = ['message_id' => 'bounded', 'content' => 'Read the contract', 'resource_ids' => [$fixture->node->id]];
    $deep = ['sheet' => 'a'];
    for ($level = 0; $level < 16; $level++) {
        $deep = ['nested' => $deep];
    }
    foreach ([
        'resource map' => ['resource_ids' => ['first' => $fixture->node->id]],
        'numeric resource' => ['resource_ids' => [7]],
        'list selection' => ['selection' => [1, 2]],
        'selection deeper than 16' => ['selection' => $deep],
    ] as $label => $override) {
        expect($this->postJson($url.'/messages', [...$message, ...$override])->status())->toBe(400, $label);
    }
    foreach (['+1', '01', '1e0'] as $cursor) {
        expect($this->get($url.'/events?cursor='.urlencode($cursor))->status())->toBe(400, $cursor);
    }
    expect($this->app->make(OfficeDatabase::class)->query('ai_chat_messages')->count())->toBe(0);
});

test('a provider outage before preparation shows a safe manual fallback without dispatching a write', function (): void {
    Bus::fake([ExecuteChatRun::class, DispatchApprovedCommand::class]);
    $fixture = new TextCommandFixture($this->app, automatic: false);
    $context = $fixture->context;
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($context);
    $id = $chat->post($context, $session, 'outage', 'Prepare a change', [$fixture->node->id]);
    $offline = new ScriptedChatLlm(static function (array $messages) use ($fixture): iterable {
        if (count($messages) === 1) {
            yield ['type' => 'toolInputComplete', 'tool' => 'office_read', 'input' => json_encode([
                'resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
            ], JSON_THROW_ON_ERROR)];

            return;
        }

        throw OfficeException::temporarilyUnavailable('provider details must remain private');
    });
    expect(app(ChatTurn::class)->execute($context, $id, $offline))->toBe(5);
    $events = $chat->events($context, $session, 0);
    $view = $chat->show($context, $session);
    expect(end($events)['data']['reason'])->toBe('provider_unavailable')
        ->and($view['live_fragments'][0]['reason'])->toBe('provider_unavailable')
        ->and(json_encode([$events, $view]))->not->toContain('provider details')
        ->and(app(OfficeDatabase::class)->query('ai_proposals')->count())->toBe(0)
        ->and(app(OfficeDatabase::class)->query('ai_owner_routes')->count())->toBe(0)
        ->and($chat->cancel($context, $session, $id))->toBe('cancelled');
    Bus::assertNotDispatched(DispatchApprovedCommand::class);
});

test('chat stops at the durable read boundary before creating the next tool request', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.documents.max_run_reads', 1);
    $ctx = $fixture->context;
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($ctx);
    $run = $chat->post($ctx, $session, 'limited', 'PRIVATE', [$fixture->node->id]);
    $llm = new ScriptedChatLlm(function () use ($fixture): iterable {
        yield ['type' => 'toolInputComplete', 'tool' => 'office_read', 'input' => json_encode([
            'resource_id' => $fixture->node->id,
            'selector' => ['kind' => 'text_block', 'block_id' => 'p42'],
        ], JSON_THROW_ON_ERROR)];
    });
    expect(app(ChatTurn::class)->execute($ctx, $run, $llm))->toBeNull();
    $report = app(RunReport::class)->show($ctx, $run);
    expect($report['state'])->toBe('rejected')
        ->and($report['limit_reason'])->toBe('max_run_reads')
        ->and($report['used_reads'])->toBe(1)
        ->and($report['step_count'])->toBe(1)
        ->and($chat->show($ctx, $session)['tool_calls'])->toHaveCount(1)
        ->and(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('PRIVATE', 'Pay within');
});

test('chat persists capped exponential backoff and stops at the generation limit', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    Config::set('vaulter-ai.chat.max_generation_attempts', 7);
    $context = (new TextCommandFixture($this->app))->context;
    $chat = app(ChatWorkspace::class);
    $db = app(OfficeDatabase::class);
    $session = $chat->open($context);
    $id = $chat->post($context, $session, 'transient', 'Hello', []);
    $calls = 0;
    $llm = new ScriptedChatLlm(function () use (&$calls): never {
        $calls++;
        throw OfficeException::temporarilyUnavailable();
    });

    foreach ([5, 10, 20, 40, 60, 60] as $index => $delay) {
        expect(app(ChatTurn::class)->execute($context, $id, $llm))->toBe($delay);
        $run = $db->query('ai_runs')->where('run_id', $id)->first();
        expect($run->generation_attempts)->toBe($index + 1)
            ->and($db->parseUtcTimestamp($run->next_attempt_at))->toEqual($this->fixedClock->now()->modify('+'.$delay.' seconds'))
            ->and(app(ChatTurn::class)->execute($context, $id, $llm))->toBeNull()
            ->and($calls)->toBe($index + 1);
        $this->fixedClock->advanceSeconds($delay);
    }
    expect(app(ChatTurn::class)->execute($context, $id, $llm))->toBeNull()
        ->and($calls)->toBe(7)
        ->and(app(Runs::class)->find($context, $id)?->state)->toBe('rejected');
    $events = $chat->events($context, $session, 0);
    expect(end($events)['data']['error'])->toBe('provider_unavailable');
});

test('chat distinguishes final generation timeout from run budget expiry', function (bool $runExpired): void {
    Bus::fake([ExecuteChatRun::class]);
    $context = (new TextCommandFixture($this->app))->context;
    Config::set('vaulter-ai.profiles.'.$context->profile.'.max_run_seconds', 1);
    Config::set('vaulter-ai.chat.max_generation_attempts', 1);
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($context);
    $id = $chat->post($context, $session, 'timeout', 'Hello', []);
    $llm = new ScriptedChatLlm(function () use ($runExpired): never {
        usleep(1_050_000);
        if ($runExpired) {
            $this->fixedClock->advanceSeconds(1);
        }
        throw new TimeoutException('Stream timed out');
    });

    expect(app(ChatTurn::class)->execute($context, $id, $llm))->toBeNull();
    $events = $chat->events($context, $session, 0);
    expect(end($events)['data']['error'])->toBe($runExpired ? 'limit_exceeded' : 'provider_unavailable')
        ->and(app(Runs::class)->find($context, $id)?->limitReason)->toBe($runExpired ? 'max_run_seconds' : null);
})->with([false, true]);

test('chat propagates unrelated failures after the generation deadline', function (Throwable $failure): void {
    Bus::fake([ExecuteChatRun::class]);
    $context = (new TextCommandFixture($this->app))->context;
    Config::set('vaulter-ai.profiles.'.$context->profile.'.max_run_seconds', 1);
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($context);
    $id = $chat->post($context, $session, 'failure', 'Hello', []);
    $llm = new ScriptedChatLlm(static function () use ($failure): never {
        usleep(1_050_000);
        throw $failure;
    });

    expect(fn () => app(ChatTurn::class)->execute($context, $id, $llm))->toThrow($failure)
        ->and(app(Runs::class)->listSteps($context, $id))->toBe([])
        ->and($chat->events($context, $session, 0))->toBe([]);
})->with([new TypeError('Invalid type'), new PDOException('Database timeout')]);

test('chat charges estimated usage when the provider aborts at the generation deadline', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $context = (new TextCommandFixture($this->app))->context;
    Config::set('vaulter-ai.profiles.'.$context->profile.'.max_run_seconds', 1);
    Config::set('vaulter-ai.profiles.'.$context->profile.'.max_tokens', 1);
    $chat = app(ChatWorkspace::class);
    $session = $chat->open($context);
    $id = $chat->post($context, $session, 'deadline', 'Hello', []);
    $llm = new ScriptedChatLlm(static function (): iterable {
        yield ['type' => 'textDelta', 'text' => 'partial!'];
        usleep(1_050_000);
        throw OfficeException::temporarilyUnavailable();
    });

    expect(app(ChatTurn::class)->execute($context, $id, $llm))->toBeNull();
    $steps = app(Runs::class)->listSteps($context, $id);
    $events = $chat->events($context, $session, 0);
    expect($steps)->toHaveCount(1)
        ->and($steps[0]->inputTokens)->toBeGreaterThan(0)
        ->and($steps[0]->outputTokens)->toBe(2)
        ->and(end($events)['data']['error'])->toBe('limit_exceeded');
});

test('generation attempts migration initializes existing runs and preserves counts on fresh installs', function (): void {
    $context = (new TextCommandFixture($this->app))->context;
    $run = app(Runs::class)->createOrFind($context, 'chat', 'migration', '1', []);
    $query = app(OfficeDatabase::class)->query('ai_runs')->where('run_id', $run->runId);
    $migration = require __DIR__.'/../database/migrations/0001_01_01_000713_add_generation_attempts_to_ai_runs.php';
    $migration->down();
    $migration->up();
    expect((clone $query)->value('generation_attempts'))->toBe(0);
    $query->update(['generation_attempts' => 2]);
    $migration->up();
    expect((clone $query)->value('generation_attempts'))->toBe(2);
});

test('office recovery leaves external reservations and caller-managed drafts queued', function (): void {
    Bus::fake();
    $fixture = new TextCommandFixture($this->app);
    $targets = [['resource_id' => $fixture->node->id, 'command' => 'text.replace_exact@1']];
    app(ExternalDraftRun::class)->reserve($fixture->context, 'external', $targets);
    app(OfficeWorkspaceService::class)->createDraftRun($fixture->context, 'laravel-ai', 'manual', 'Draft', $targets, executeImmediately: false);
    $this->fixedClock->advanceSeconds(120);
    $this->artisan('office:recover-runs')->assertSuccessful();
    Bus::assertNotDispatched(ResumeOfficeRun::class);
    expect(app(OfficeDatabase::class)->query('ai_runs')->where('state', 'queued')->count())->toBe(2);
});

test('chat tool polling renews the recovery grace without blocking the next poll', function (): void {
    Bus::fake();
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $chat = app(ChatWorkspace::class);
    $id = $chat->post($context, $chat->open($context), 'poll', 'Read a block', [$fixture->node->id]);
    $runs = app(Runs::class);
    $lease = $runs->claimLease($context, $id);
    $db = app(OfficeDatabase::class);
    $ledger = app(ToolCallLedger::class);
    $input = json_encode(['resource_id' => $fixture->node->id, 'selector' => ['kind' => 'text_block', 'block_id' => 'p42']], JSON_THROW_ON_ERROR);
    $call = $db->transaction(fn (): array => $ledger->request($context, $id, $lease, 1, OfficeOperation::Read, $input), $context->tenantId);
    $ledger->claim($context, $id, $lease, $call['id']);
    $runs->releaseLease($context, $id, $lease);
    $turn = app(ChatTurn::class);
    $llm = new ScriptedChatLlm(fn () => []);
    foreach ([0, 5] as $seconds) {
        $this->fixedClock->advanceSeconds($seconds);
        expect($turn->execute($context, $id, $llm))->toBe(5)
            ->and($db->parseUtcTimestamp($db->query('ai_runs')->where('run_id', $id)->value('next_attempt_at')))
            ->toEqual($this->fixedClock->now()->modify('+60 seconds'));
        $this->artisan('office:recover-runs')->assertSuccessful();
        Bus::assertNotDispatched(ResumeOfficeRun::class);
    }
    $this->fixedClock->advanceSeconds(60);
    $this->artisan('office:recover-runs')->assertSuccessful();
    Bus::assertDispatchedTimes(ResumeOfficeRun::class, 1);
});

test('office recovery republishes only due lease-less runs once per reservation', function (string $state): void {
    Bus::fake();
    $context = (new TextCommandFixture($this->app))->context;
    $runs = $this->app->make(Runs::class);
    $db = $this->app->make(OfficeDatabase::class);
    $run = $runs->createOrFind($context, 'chat', 'missing-job', 'v1', []);
    $lease = $runs->claimLease($context, $run->runId);
    $runs->releaseLease($context, $run->runId, $lease, $state, 30);
    $this->artisan('office:recover-runs')->assertSuccessful();
    Bus::assertNotDispatched(ResumeOfficeRun::class);
    $this->fixedClock->advanceSeconds(30);
    $this->artisan('office:recover-runs')->assertSuccessful();
    $this->artisan('office:recover-runs')->assertSuccessful();
    Bus::assertDispatchedTimes(ResumeOfficeRun::class, 1);
    $job = Bus::dispatched(ResumeOfficeRun::class)->first();
    expect($job->runId)->toBe($run->runId)
        ->and($db->parseUtcTimestamp($job->reservedUntil))->toEqual($this->fixedClock->now()->modify('+60 seconds'))
        ->and($runs->claimLease($context, $run->runId))->toBeNull();
    $this->fixedClock->advanceSeconds(61);
    $this->artisan('office:recover-runs')->assertSuccessful();
    Bus::assertDispatchedTimes(ResumeOfficeRun::class, 2);
    $job->handle($runs, app(HostPolicy::class), new OfficeRegistry, app(Dispatcher::class), new ChatTestContext($context));
    Bus::assertDispatchedTimes(ExecuteChatRun::class, 1);
    Bus::dispatched(ResumeOfficeRun::class)->last()->handle($runs, app(HostPolicy::class), new OfficeRegistry, app(Dispatcher::class), new ChatTestContext($context));
    Bus::assertDispatchedTimes(ExecuteChatRun::class, 1);
    Bus::assertDispatched(ExecuteChatRun::class, fn (ExecuteChatRun $chat): bool => $chat->runId === $run->runId);
    expect($runs->claimLease($context, $run->runId))->not->toBeNull();
})->with(['queued', 'reconcile']);

test('office recovery migration extends the ready index and rolls back cleanly', function (): void {
    $db = app(OfficeDatabase::class);
    $connection = $db->connection();
    $index = $db->table('ai_runs_ready');
    $definition = fn () => $db->driver() === 'pgsql'
        ? $connection->table('pg_indexes')->where('indexname', $index)->value('indexdef')
        : $connection->table('sqlite_master')->where('name', $index)->value('sql');
    $migration = require __DIR__.'/../database/migrations/0001_01_01_000714_add_office_dispatch_recovery.php';
    $migration->down();
    expect($definition())->not->toContain('reconcile')
        ->and($connection->getSchemaBuilder()->hasColumn($db->table('ai_runs'), 'worker_managed'))->toBeFalse()
        ->and($connection->getSchemaBuilder()->hasColumn($db->table('ai_dispatches'), 'last_error'))->toBeFalse();
    $migration->up();
    expect($definition())->toContain('reconcile', 'queued', 'running', 'partially_applied')
        ->and($connection->getSchemaBuilder()->hasColumn($db->table('ai_runs'), 'worker_managed'))->toBeTrue()
        ->and($connection->getSchemaBuilder()->hasColumn($db->table('ai_dispatches'), 'last_error'))->toBeTrue();
});

function chatInvalidPreference(OfficeException $exception): void
{
    expect($exception->errorCode)->toBe(ErrorCode::InvalidInput);
}

test('chat rejects missing and stale recipient consent before dispatch', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $fixture->authorizeHttp();
    $chat = $this->app->make(ChatWorkspace::class);
    $context = $fixture->context;
    $missing = $chat->open($context);
    $stale = $chat->open($context, consentedRecipient: 'other');
    Config::set('vaulter-ai.profiles.documents.consent_required', true);

    foreach ([$missing, $stale] as $session) {
        $this->withToken('scenario-test-token')->postJson("/office/chat/sessions/{$session}/messages", [
            'message_id' => 'no-consent', 'content' => 'Private', 'resource_ids' => [$fixture->node->id],
        ])->assertConflict()->assertJsonPath('error.code', 'consent_required');
    }
    Bus::assertNotDispatched(ExecuteChatRun::class);
    expect(fn () => $chat->open($context, consentedRecipient: 'other'))->toThrow(chatInvalidPreference(...))
        ->and(fn () => $chat->updatePreferences($context, $missing, null, null, 'other', 'other'))->toThrow(chatInvalidPreference(...));
});

test('chat pins the consented provider for execution and retries', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $context = (new TextCommandFixture($this->app))->context;
    Config::set('vaulter-ai.profiles.documents.consent_required', true);
    Config::set('vaulter-ai.profiles.documents.allowed_connections', ['office_model', 'second']);
    $chat = $this->app->make(ChatWorkspace::class);
    $runs = $this->app->make(Runs::class);
    $session = $chat->open($context, provider: 'second');
    $chat->updatePreferences($context, $session, null, null, 'second', 'second');
    $run = $chat->post($context, $session, 'first', 'Question', []);
    expect($runs->find($context, $run)->input['provider_connection'])->toBe('second');
    $chat->cancel($context, $session, $run);
    $retry = $chat->retry($context, $session, $run);
    expect($runs->find($context, $retry)->input['provider_connection'])->toBe('second');

    $this->app->make(ChatTurn::class)->execute($context, $retry, new ScriptedChatLlm(function (array $messages, array $tools, HostProfile $profile): iterable {
        expect($profile->providerConnection)->toBe('second');
        yield ['type' => 'textDelta', 'text' => 'Answer'];
        yield ['type' => 'finish'];
    }));
    expect($runs->find($context, $retry)->state)->toBe('completed');

    $pending = $chat->post($context, $session, 'pending', 'Private', []);
    $chat->updatePreferences($context, $session, 'office_model', null, 'office_model', 'office_model');
    $this->app->make(ChatTurn::class)->execute($context, $pending, new ScriptedChatLlm(fn (): never => throw new RuntimeException('Consent revoked')));
    expect($runs->find($context, $pending)->state)->toBe('rejected');
});

test('chat separates connection ids from recipients, rechecks consent before each round, and reports effective provider status', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    Config::set('vaulter-ai.profiles.documents.consent_required', true);
    Config::set('vaulter-ai.profiles.documents.allowed_connections', ['office_model', 'ext']);
    Config::set('vaulter-ai.profiles.documents.connection_recipients', ['ext' => 'vendor-a']);
    Config::set('vaulter-ai.secret_store.connections.ext', [
        'driver' => 'openai',
        'key' => 'ext-secret-key',
        'model' => 'ext-model',
    ]);

    $chat = $this->app->make(ChatWorkspace::class);
    $runs = $this->app->make(Runs::class);
    expect(fn () => $chat->open($context, provider: 'ext', consentedRecipient: 'ext'))
        ->toThrow(chatInvalidPreference(...));

    $session = $chat->open($context, provider: 'ext', consentedRecipient: 'vendor-a');
    expect($chat->show($context, $session)['provider']['connection'])->toBe('ext');

    $run = $chat->post($context, $session, 'multi-step', 'Check doc', [$fixture->node->id]);
    $llmCalls = 0;
    $this->app->make(ChatTurn::class)->execute($context, $run, new ScriptedChatLlm(
        function () use (&$llmCalls, $chat, $context, $session, $fixture): iterable {
            $llmCalls++;
            if ($llmCalls === 1) {
                $chat->updatePreferences($context, $session, 'office_model', null, 'office_model', 'office_model');
                yield ['type' => 'toolInputComplete', 'tool' => 'office_read', 'input' => json_encode([
                    'resource_id' => $fixture->node->id,
                    'selector' => ['kind' => 'text_block', 'block_id' => 'p71'],
                ], JSON_THROW_ON_ERROR)];

                return;
            }
            throw new RuntimeException('Second provider call must not run after consent revocation');
        },
    ));
    $events = $chat->events($context, $session, 0);
    $finished = collect($events)
        ->first(fn (array $event): bool => $event['type'] === 'run.finished' && ($event['data']['run_id'] ?? null) === $run);
    expect($llmCalls)->toBe(1)
        ->and($runs->find($context, $run)->state)->toBe('rejected')
        ->and($finished['data']['error'] ?? json_encode($events))->toBe('consent_required');

    $staleSession = $chat->open($context, provider: 'ext', consentedRecipient: 'vendor-a');
    Config::set('vaulter-ai.profiles.documents.allowed_connections', ['office_model']);
    $staleSnapshot = $chat->show($context, $staleSession)['provider'];
    expect($staleSnapshot['connection'])->toBe('ext')
        ->and($staleSnapshot['configured'])->toBeFalse();
});

test('chat defaults to the profile connection without consent and rejects unlisted providers', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $context = (new TextCommandFixture($this->app))->context;
    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($context);
    $run = $chat->post($context, $session, 'first', 'Question', []);
    expect($this->app->make(Runs::class)->find($context, $run)->input['provider_connection'])->toBe('office_model');
    $chat->updatePreferences($context, $session, 'other', null, null, null);
    expect(fn () => $chat->post($context, $session, 'second', 'Question', []))->toThrow(chatInvalidPreference(...));
    Config::set('vaulter-ai.profiles.documents.allowed_connections', ['office_model', 'other']);
    $chat->cancel($context, $session, $run);
    $retry = $chat->retry($context, $session, $run);
    expect($this->app->make(Runs::class)->find($context, $retry)->input['provider_connection'])->toBe('office_model');
});

test('chat bounds preference lengths on open and update', function (?string $provider, ?string $model, ?string $consent): void {
    $context = (new TextCommandFixture($this->app))->context;
    $chat = $this->app->make(ChatWorkspace::class);
    $session = $chat->open($context);
    expect(fn () => $chat->open($context, provider: $provider, model: $model, consentedRecipient: $consent))
        ->toThrow(chatInvalidPreference(...))
        ->and(fn () => $chat->updatePreferences($context, $session, $provider, $model, $consent, $consent))
        ->toThrow(chatInvalidPreference(...));
})->with([
    'provider' => [str_repeat('p', 65), null, null],
    'model' => [null, str_repeat('m', 129), null],
    'recipient' => [null, null, str_repeat('r', 129)],
]);

test('chat feeds out-of-scope tool errors back to the model and emits terminal events on recovery cancel', function (): void {
    Bus::fake([ExecuteChatRun::class]);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $chat = $this->app->make(ChatWorkspace::class);
    $runs = $this->app->make(Runs::class);
    $session = $chat->open($context);
    $run = $chat->post($context, $session, 'hallucinated', 'Read missing doc', [$fixture->node->id]);
    $round = 0;
    $this->app->make(ChatTurn::class)->execute($context, $run, new ScriptedChatLlm(function (array $messages) use (&$round): iterable {
        $round++;
        if ($round === 1) {
            yield ['type' => 'toolInputComplete', 'tool' => 'office_read', 'input' => json_encode([
                'resource_id' => '00000000-0000-0000-0000-000000000099',
                'selector' => ['kind' => 'text_block', 'block_id' => 'p1'],
            ], JSON_THROW_ON_ERROR)];

            return;
        }
        $last = $messages[array_key_last($messages)];
        expect($last['role'])->toBe('tool')
            ->and($last['response']['error']['code'] ?? null)->toBe('resource_unavailable');
        yield ['type' => 'textDelta', 'text' => 'Recovered'];
        yield ['type' => 'finish'];
    }));
    expect($round)->toBe(2)
        ->and($runs->find($context, $run)->state)->toBe('completed');

    $cancelledRun = $chat->post($context, $session, 'stale-cancel', 'Cancel me', [$fixture->node->id]);
    $lease = $runs->claimLease($context, $cancelledRun, 1);
    $this->app->make(OfficeDatabase::class)->query('ai_runs')->where('run_id', $cancelledRun)->update(['cancel_requested' => true]);
    $this->fixedClock->advanceSeconds(5);
    $this->artisan('office:recover-runs')->assertSuccessful();
    $finished = collect($chat->events($context, $session, 0))
        ->first(fn (array $event): bool => $event['type'] === 'run.finished' && ($event['data']['run_id'] ?? null) === $cancelledRun);
    expect($lease)->not->toBeNull()
        ->and($finished['data']['state'] ?? null)->toBe('cancelled');
});

test('host profile clamps per-request output tokens separately from run budget', function (): void {
    $runBudget = new HostProfile('documents', 'laravel-ai', 'office_model', [], ApprovalMode::Human, maxTokens: 300_000);
    expect($runBudget->requestMaxOutputTokens(4096))->toBe(4096);

    $explicit = new HostProfile('documents', 'laravel-ai', 'office_model', [], ApprovalMode::Human, maxTokens: 300_000, maxOutputTokens: 2048);
    expect($explicit->requestMaxOutputTokens(4096))->toBe(2048);

    $tight = new HostProfile('documents', 'laravel-ai', 'office_model', [], ApprovalMode::Human, maxTokens: 512, maxOutputTokens: 2048);
    expect($tight->requestMaxOutputTokens(4096))->toBe(512);

    Config::set('vaulter-ai.profiles.documents.max_output_tokens', 1536);
    expect($this->app->make(HostPolicy::class)->profile((new TextCommandFixture($this->app))->context)->maxOutputTokens)->toBe(1536);
});

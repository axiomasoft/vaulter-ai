<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\ReadTokens;
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Core\Workspace\ProposalDiffBuilder;
use Vaulter\Ai\Mail\Commands\CreateMailDraft;
use Vaulter\Ai\Mail\Commands\DraftMailReply;
use Vaulter\Ai\Mail\Contracts\MailCommandExecutor;
use Vaulter\Ai\Mail\Contracts\MailSource;
use Vaulter\Ai\Mcp\Auth\McpPrincipal;
use Vaulter\Ai\Mcp\ToolCatalog;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeAdaptersTestCase;

uses(OfficeAdaptersTestCase::class);

beforeEach(function (): void {
    $source = new class implements MailSource
    {
        /** @var list<string> */
        public array $to = ['ops@example.test'];

        /** @var list<string> */
        public array $cc = ['outsider@external.test'];

        public function readFolderList(CallContext $context, ResourceEntry $resource, ?int $limit, ?string $cursor): array
        {
            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'generation' => 1,
                'position' => 1,
                'folders' => [
                    ['folder_id' => 'inbox', 'name' => 'Inbox', 'unread_count' => 2, 'message_count' => 14],
                    ['folder_id' => 'drafts', 'name' => 'Drafts', 'unread_count' => 0, 'message_count' => 1],
                ],
            ];
        }

        public function readThread(CallContext $context, ResourceEntry $resource, string $threadId, ?int $limit, ?string $cursor): ?array
        {
            if ($threadId !== 'th-1') {
                return null;
            }

            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'thread_id' => 'th-1',
                'mail_subject' => 'Contract Renewal',
                'generation' => 1,
                'position' => 1,
                'messages' => [
                    ['message_id' => 'msg-1', 'from' => 'legal@example.test', 'sent_at' => '2026-12-20T10:00:00Z', 'snippet' => 'Please review clause 4.'],
                ],
            ];
        }

        public function readMessage(CallContext $context, ResourceEntry $resource, string $messageId): ?array
        {
            if ($messageId !== 'msg-1') {
                return null;
            }

            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'message_id' => 'msg-1',
                'thread_id' => 'th-1',
                'mail_subject' => 'Contract Renewal',
                'from' => 'legal@example.test',
                'to' => $this->to,
                'cc' => $this->cc,
                'sent_at' => '2026-12-20T10:00:00Z',
                'text_body' => 'Please review clause 4 before Friday.',
                'generation' => 1,
                'position' => 1,
            ];
        }

        public function searchCitations(CallContext $context, ResourceEntry $resource, string $query): array
        {
            return [
                ['message_id' => 'msg-1', 'thread_id' => 'th-1', 'snippet' => 'Please review clause 4'],
            ];
        }
    };

    $executor = new class implements MailCommandExecutor
    {
        public int $draftsSaved = 0;

        public ?PreparedPlan $lastDraft = null;

        /** @var array<string, CommandOutcome> */
        private array $outcomes = [];

        public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
        {
            expect($plan->preconditions['send'] ?? null)->toBeFalse();
            $this->lastDraft = $plan;
            $this->draftsSaved++;
            $outcome = new CommandOutcome($scope->commandId, 'committed', 'rcpt-mail-'.$this->draftsSaved, new Marker(1, 2));
            $this->outcomes[$scope->commandId] = $outcome;

            return $outcome;
        }

        public function status(CommandScope $scope): CommandOutcome
        {
            return $this->outcomes[$scope->commandId]
                ?? throw OfficeException::operationUnknown();
        }

        public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
        {
            return (object) [
                'receipt_id' => $receiptId,
                'mode' => $mode,
                'outcome' => 'passed',
                'marker' => (object) ['generation' => 1, 'position' => 2],
                'checks' => [
                    (object) ['name' => 'mail_draft_present', 'passed' => true, 'actual' => 'draft-1'],
                ],
            ];
        }
    };

    $directory = new InMemoryResourceDirectory;
    $directory->put('t1', 'p1', 'user/editor', new ResourceEntry('mb-1', ResourceType::Mail, 'Primary Mailbox', 'snapshot'), ['view', 'edit']);

    $this->app->instance(MailSource::class, $source);
    $this->app->instance(MailCommandExecutor::class, $executor);
    $this->app->instance(ResourceDirectory::class, $directory);
    $this->app->forgetScopedInstances();

    Config::set('vaulter-ai.profiles.mail_human', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => [CreateMailDraft::COMMAND, DraftMailReply::COMMAND],
        'additional_read_selectors' => ['search_citations'],
    ]);
    Config::set('vaulter-ai.profiles.mail_auto', [
        'executor' => 'laravel-ai',
        'approval' => 'automatic',
        'commands' => [CreateMailDraft::COMMAND],
    ]);

    $ctx = new CallContext('t1', 'p1', 'user/editor', 'mail_human', '1');
    $this->app->instance(ApprovedCommandContextResolver::class, new class($ctx) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $ctx) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $this->ctx->tenantId === $tenantId ? $this->ctx : null;
        }
    });
    $this->ctx = $ctx;
    $this->source = $source;
    $this->executor = $executor;
});

test('Mail adapter enforces human-gated draft-only commands, blocks header injection and automatic send, and keeps MCP office_commit disabled', function (): void {
    $ctx = $this->ctx;
    $executor = $this->executor;
    $registry = $this->app->make(OfficeRegistry::class);
    expect($registry->reader(ResourceType::Mail))->not->toBeNull()
        ->and($registry->command('mail.send@1'))->toBeNull();

    // Octane scoped flush preserves Mail registration.
    $this->app->forgetScopedInstances();
    expect($this->app->make(OfficeRegistry::class)->reader(ResourceType::Mail))->not->toBeNull();

    // MCP catalog NEVER exposes office_commit for Mail resources.
    $principal = new McpPrincipal($ctx, ['office.read', 'office.draft'], 'https://id.example.test', 'user-1', 'client-1', 'grant-1');
    $mcpDiscovery = $this->app->make(ToolCatalog::class)->forResource($principal, 'mb-1');
    expect(array_column($mcpDiscovery['tools'], 'name'))->not->toContain('office_commit')
        ->and($mcpDiscovery['capabilities']['commands'])->toBe([CreateMailDraft::COMMAND, DraftMailReply::COMMAND]);

    $caps = $this->app->make(OfficeCapabilities::class)->forResource($ctx, 'mb-1');
    expect($caps['selectors'])->toBe(['mail_folder_list', 'mail_thread', 'mail_message']);

    $office = $this->app->make(Office::class);
    $validator = $this->app->make(WireValidator::class)->withFeatures(['mail', 'search_citations']);

    $folders = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'mb-1',
        'selector' => (object) ['kind' => 'mail_folder_list'],
    ]));
    $msg = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'mb-1',
        'selector' => (object) ['kind' => 'mail_message', 'message_id' => 'msg-1'],
    ]));
    expect($folders->ok)->toBeTrue()
        ->and($validator->isValidMessage($folders->toStdClass()))->toBeTrue()
        ->and($msg->ok)->toBeTrue()
        ->and($validator->isValidMessage($msg->toStdClass()))->toBeTrue();

    // Header injection in subject and invalid email are rejected.
    $injected = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'mb-1',
        'command' => CreateMailDraft::COMMAND,
        'read_token' => $folders->result->read_token,
        'arguments' => (object) [
            'to' => ['legal@example.test'],
            'subject' => "Hello\r\nBcc: attacker@evil.test",
            'body' => 'Body',
        ],
    ]));
    expect($injected->ok)->toBeFalse()
        ->and($injected->errorCode)->toBe(ErrorCode::InvalidInput);

    // Automatic approval profile is refused (never auto-drafts/auto-sends).
    $autoCtx = new CallContext('t1', 'p1', 'user/editor', 'mail_auto', '1');
    $autoRead = $office->handle($autoCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'mb-1',
        'selector' => (object) ['kind' => 'mail_folder_list'],
    ]));
    $autoPrep = $office->handle($autoCtx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'mb-1',
        'command' => CreateMailDraft::COMMAND,
        'read_token' => $autoRead->result->read_token,
        'arguments' => (object) [
            'to' => ['legal@example.test'],
            'subject' => 'Follow up',
            'body' => 'Draft body',
        ],
    ]));
    expect($autoPrep->ok)->toBeFalse()
        ->and($autoPrep->errorCode)->toBe(ErrorCode::UnsupportedContent);

    // Prepare draft reply -> 0 writes before human approval -> approve -> commit -> verify.
    $prepReply = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'mb-1',
        'command' => DraftMailReply::COMMAND,
        'read_token' => $msg->result->read_token,
        'arguments' => (object) [
            'message_id' => 'msg-1',
            'body' => 'Clause 4 looks good to us.',
            'reply_all' => false,
        ],
    ]));
    expect($prepReply->ok)->toBeTrue()
        ->and($prepReply->result->approval)->toBe('human')
        ->and($executor->draftsSaved)->toBe(0);

    $stored = $this->app->make(Proposals::class)->find($ctx, 'mb-1', (string) $prepReply->result->proposal_id);
    expect($this->app->make(ProposalDiffBuilder::class)->build($stored))->toMatchArray([
        'kind' => 'mail_draft_reply',
        'message_id' => 'msg-1',
        'resolved_to' => ['legal@example.test'],
        'resolved_cc' => [],
        'send' => false,
    ]);

    $decision = $this->app->make(OfficeWorkspaceService::class)->decideProposal(
        $ctx,
        (string) $prepReply->result->proposal_id,
        (string) $prepReply->result->digest,
        true,
    );
    expect($decision['won'])->toBeTrue()
        ->and($executor->draftsSaved)->toBe(1);

    $verify = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Verify, (object) [
        'resource_id' => 'mb-1',
        'receipt_id' => $decision['proposal']['execution']['receipt_id'],
        'mode' => 'at_commit',
    ]));
    expect($verify->ok)->toBeTrue()
        ->and($verify->result->outcome)->toBe('passed');
});

test('reply-all shows the exact draft recipients including an outside CC before approval', function (array $selector): void {
    $this->source->to[] = 'LEGAL@example.test';
    $this->source->cc[] = 'OPS@example.test';
    $office = $this->app->make(Office::class);
    $read = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'mb-1',
        'selector' => (object) $selector,
    ]));
    $reply = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'mb-1',
        'command' => DraftMailReply::COMMAND,
        'read_token' => $read->result->read_token,
        'arguments' => (object) ['message_id' => 'msg-1', 'body' => 'Reviewed.', 'reply_all' => true],
    ]));
    expect($reply->ok)->toBeTrue();

    $plan = $reply->result;
    $stored = $this->app->make(Proposals::class)->find($this->ctx, 'mb-1', $plan->proposal_id);
    $workspace = $this->app->make(OfficeWorkspaceService::class);
    $diff = $workspace->showProposal($this->ctx, $plan->proposal_id)['diff'];
    $expected = [
        'message_id' => 'msg-1',
        'thread_id' => 'th-1',
        'reply_all' => true,
        'resolved_to' => ['legal@example.test', 'ops@example.test'],
        'resolved_cc' => ['outsider@external.test'],
        'body' => 'Reviewed.',
        'send' => false,
    ];
    expect($stored->plan->preconditions)->toMatchArray($expected)
        ->and($diff)->toMatchArray(['kind' => 'mail_draft_reply'] + $expected)
        ->and($diff)->not->toHaveKey('source_recipients')
        ->and($this->executor->draftsSaved)->toBe(0);

    $workspace->decideProposal($this->ctx, $plan->proposal_id, $plan->digest, true);
    expect($this->executor->lastDraft->preconditions)->toBe($stored->plan->preconditions);
})->with([
    'message' => [['kind' => 'mail_message', 'message_id' => 'msg-1']],
    'thread' => [['kind' => 'mail_thread', 'thread_id' => 'th-1']],
]);

test('a recipient change invalidates the message read and an already prepared reply even at the same marker', function (string $field): void {
    $office = $this->app->make(Office::class);
    $read = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'mb-1',
        'selector' => (object) ['kind' => 'mail_message', 'message_id' => 'msg-1'],
    ]));
    $token = $read->result->read_token;
    expect($this->app->make(ReadTokens::class)->verify($this->ctx, $token, 'mb-1')->dependencies)
        ->toMatchArray(['to' => $this->source->to, 'cc' => $this->source->cc]);

    $prepare = new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'mb-1',
        'command' => DraftMailReply::COMMAND,
        'read_token' => $token,
        'arguments' => (object) ['message_id' => 'msg-1', 'body' => 'Reviewed.', 'reply_all' => true],
    ]);
    $reply = $office->handle($this->ctx, $prepare);
    expect($reply->ok)->toBeTrue();

    $this->source->{$field}[] = 'late@external.test';
    expect($office->handle($this->ctx, $prepare)->errorCode)->toBe(ErrorCode::PreconditionFailed);

    $plan = $reply->result;
    $decision = $this->app->make(OfficeWorkspaceService::class)->decideProposal($this->ctx, $plan->proposal_id, $plan->digest, true);
    expect($decision['proposal']['diff']['resolved_'.$field])->not->toContain('late@external.test')
        ->and($decision['proposal']['execution']['owner_status'])->toBe('rejected')
        ->and($this->executor->draftsSaved)->toBe(0);
})->with(['to', 'cc']);

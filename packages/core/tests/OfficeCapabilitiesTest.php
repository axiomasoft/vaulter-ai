<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Vaulter\Ai\Core\Actions\ResolveProposal;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\CommandOwner;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\OfficeCommand;
use Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\CommandOutcome;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\DispatchApprovedCommand;
use Vaulter\Ai\Core\Operations\Commit;
use Vaulter\Ai\Core\Persistence\CompositeResourceDirectory;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\ReadTokens;
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Workspace\ChatTools;
use Vaulter\Ai\Html\Read\HtmlSectionReader;
use Vaulter\Ai\Pdf\Read\PdfPageReader;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TextCommandFixture;

uses(OfficeTestCase::class);

function bindCapabilitiesDirectory(object $test): array
{
    $directory = new InMemoryResourceDirectory;
    $book = new ResourceEntry('book-17', ResourceType::Sheet, 'Budget', 'sheets');
    $doc = new ResourceEntry('doc-1', ResourceType::Text, 'Contract', 'documents');
    $directory->put('61', 'default', 'user/editor', $book, ['view', 'edit']);
    $directory->put('61', 'default', 'user/editor', $doc, ['view', 'edit']);
    $directory->put('61', 'default', 'user/reader', $book, ['view']);
    app()->instance(ResourceDirectory::class, $directory);
    app()->instance(CommandWriteCapability::class, new class implements CommandWriteCapability
    {
        public function canWrite(CallContext $context, ResourceEntry $resource, CommandDescriptor $descriptor): bool
        {
            return true;
        }
    });

    $editor = new CallContext('61', 'default', 'user/editor', 'default', '1');
    $reader = new CallContext('61', 'default', 'user/reader', 'default', '1');
    app()->instance(CallContextResolver::class, new class($editor, $reader) implements CallContextResolver
    {
        public function __construct(
            private readonly CallContext $editor,
            private readonly CallContext $reader,
        ) {}

        public function resolve(Request $request): ?CallContext
        {
            return match ($request->bearerToken()) {
                'editor-token' => $this->editor,
                'reader-token' => $this->reader,
                default => null,
            };
        }
    });

    return [$editor, $reader, $directory];
}

test('OfficeCapabilities computes profile and per-resource capabilities with ACL and opt-in flags', function (): void {
    config()->set('vaulter-ai-sheets.range_read.enabled', true);
    config()->set('vaulter-ai-sheets.range_read.max_cells', 100);
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1', 'sheet.fill_formula@1', 'sheet.fill_formula@2'],
        'additional_read_selectors' => ['sheet_range'],
    ]);

    [$editor, $reader] = bindCapabilitiesDirectory($this);

    /** @var OfficeCapabilities $caps */
    $caps = $this->app->make(OfficeCapabilities::class);

    $editorBook = $caps->forResource($editor, 'book-17');
    expect($editorBook['version'])->toBe(1)
        ->and($editorBook['resource_id'])->toBe('book-17')
        ->and($editorBook['resource_type'])->toBe('sheet')
        ->and($editorBook['write_mode'])->toBe('snapshot')
        ->and($editorBook['read_only'])->toBeFalse()
        ->and($editorBook['selectors'])->toBe(['sheet_catalog', 'sheet_table', 'sheet_range'])
        ->and($editorBook['commands'])->toBe(['sheet.fill_formula@1', 'sheet.fill_formula@2'])
        ->and($editorBook['command_permissions'])->toBe([
            'sheet.fill_formula@1' => 'edit',
            'sheet.fill_formula@2' => 'edit',
        ])
        ->and($editorBook['operations'])->toBe([
            'office.read', 'office.describe', 'office.prepare', 'office.commit', 'office.status', 'office.verify',
        ])
        ->and($editorBook['limits'])->toBe([
            'read_max_rows' => 20,
            'read_max_bytes' => 16384,
            'range_max_cells' => 100,
        ]);

    $readerBook = $caps->forResource($reader, 'book-17');
    expect($readerBook['commands'])->toBe([])
        ->and($readerBook['write_mode'])->toBe('read_only')
        ->and($readerBook['read_only'])->toBeTrue()
        ->and($readerBook['command_permissions'])->toBe([])
        ->and($readerBook['operations'])->toBe(['office.read', 'office.status', 'office.verify']);

    $editorDoc = $caps->forResource($editor, 'doc-1');
    expect($editorDoc['selectors'])->toBe(['text_outline', 'text_block'])
        ->and($editorDoc['limits']['range_max_cells'])->toBeNull();
});

test('an explicit resource lock wins even with a permissive host write capability', function (): void {
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai',
        'approval' => 'automatic',
        'commands' => ['text.replace_exact@1'],
    ]);
    [$editor, , $directory] = bindCapabilitiesDirectory($this);
    $office = app(OfficeCapabilities::class);
    expect($office->forResource($editor, 'doc-1')['approval'])->toBe('automatic');
    $directory->put('61', 'default', 'user/editor', new ResourceEntry('doc-1', ResourceType::Text, 'Contract', 'read_only'), ['view', 'edit']);
    $locked = $office->forResource($editor, 'doc-1');
    expect($locked['commands'])->toBe([])
        ->and($locked['unavailable_reason'])->toBe('read_only')
        ->and($locked)->not->toHaveKey('approval');
});

test('read_only rejects writes before token processing and keeps only read tools with a permissive host', function (OfficeOperation $operation): void {
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai', 'approval' => 'automatic', 'commands' => ['text.replace_exact@1'],
    ]);
    [$editor, , $directory] = bindCapabilitiesDirectory($this);
    $directory->put('61', 'default', 'user/editor', new ResourceEntry('doc-1', ResourceType::Text, 'Contract', 'read_only'), ['view', 'edit']);
    $input = ['resource_id' => 'doc-1', 'command' => 'text.replace_exact@1'];
    if ($operation === OfficeOperation::Prepare) {
        $input['read_token'] = 'obsolete';
        $input['arguments'] = (object) ['block_id' => 'p42', 'expected' => '15', 'replacement' => '30'];
    }
    $response = app(Office::class)->handle($editor, new OfficeRequest(1, $operation, (object) $input));
    expect($response->errorCode)->toBe(ErrorCode::UnsupportedContent);
    $tools = app(ChatTools::class)->catalog($editor, ['doc-1']);
    expect(array_keys($tools))->toBe(['office_read', 'office_status', 'office_verify']);
})->with([OfficeOperation::Describe, OfficeOperation::Prepare]);

test('a lock applied after preparation stops a new effect but permits receipt replay', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $previous = $fixture->prepare();
    $committed = $fixture->call(OfficeOperation::Commit, $fixture->commitInput($previous));
    expect($committed->ok)->toBeTrue();
    $pending = $fixture->prepare('30', '45');
    $snapshot = $fixture->snapshot();
    $directory = new InMemoryResourceDirectory;
    $entry = new ResourceEntry($fixture->node->id, ResourceType::Text, 'Contract', 'read_only');
    $directory->put('61', 'default', $fixture->context->effectiveSubject, $entry, ['view', 'edit']);
    app()->instance(ResourceDirectory::class, $directory);
    app()->forgetInstance(Commit::class);
    $commit = app(Commit::class);
    $call = fn (object $proposal, string $key) => $commit->handle($fixture->context, new OfficeRequest(1, OfficeOperation::Commit, (object) [
        'resource_id' => $entry->resourceId, ...$fixture->commitInput($proposal, $key),
    ]));
    expect(fn () => $call($pending, 'edit-2'))->toThrow(function (OfficeException $e): void {
        expect($e->errorCode)->toBe(ErrorCode::UnsupportedContent);
    });
    expect($fixture->snapshot()->stateVersion)->toBe($snapshot->stateVersion)
        ->and(app(OfficeDatabase::class)->query('ai_owner_routes')->count())->toBe(1)
        ->and($call($previous, 'edit-1')->result->receipt_id)->toBe($committed->result->receipt_id);
});

test('GET /capabilities enforces headers, schema_for filtering, duplicate query guards, and ACL', function (): void {
    config()->set('vaulter-ai-sheets.range_read.enabled', true);
    config()->set('vaulter-ai-sheets.range_read.max_cells', 100);
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['text.replace_exact@1', 'sheet.fill_formula@1', 'sheet.fill_formula@2'],
        'additional_read_selectors' => ['sheet_range'],
    ]);

    [, , $directory] = bindCapabilitiesDirectory($this);

    $this->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17')
        ->assertStatus(401)
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertJsonPath('error.code', 'authentication_required');

    foreach ([
        '/api/vaulter-ai/v1/capabilities',
        '/api/vaulter-ai/v1/capabilities?resource_id=',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.search',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office_read',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&resource_id=doc-1',
        '/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.read&schema_for=office.status',
    ] as $badUrl) {
        $this->withToken('editor-token')->getJson($badUrl)
            ->assertStatus(400)
            ->assertHeader('Vaulter-Office-Discovery', '1')
            ->assertJsonPath('error.code', 'invalid_input');
    }

    $readRes = $this->withToken('editor-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.read')
        ->assertOk()
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertHeader('Vary', 'Authorization, Cookie');
    expect($readRes->headers->get('Cache-Control'))->toContain('no-store')
        ->and($readRes->json('data.input_schema.type'))->toBe('object')
        ->and(json_encode($readRes->json('data.input_schema')))->toContain('sheet_range');

    $commitRes = $this->withToken('editor-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.commit')
        ->assertOk();
    expect($commitRes->json('data.input_schema.required'))->toContain('command_id');

    $readerCapRes = $this->withToken('reader-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17')
        ->assertOk()
        ->assertJsonPath('data.write_mode', 'read_only')
        ->assertJsonPath('data.read_only', true);
    expect((string) $readerCapRes->getContent())->toContain('"command_permissions":{}');

    $this->withToken('reader-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17&schema_for=office.commit')
        ->assertStatus(404)
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertJsonPath('error.code', 'resource_unavailable');

    $directory->revoke('61', 'default', 'user/reader', 'book-17');
    $this->withToken('reader-token')
        ->getJson('/api/vaulter-ai/v1/capabilities?resource_id=book-17')
        ->assertStatus(404)
        ->assertHeader('Vaulter-Office-Discovery', '1')
        ->assertJsonPath('error.code', 'resource_unavailable');
});

test('office.read refuses sheet_range with unsupported_content when disabled in profile', function (): void {
    config()->set('vaulter-ai-sheets.range_read.enabled', true);
    config()->set('vaulter-ai.profiles.default', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['sheet.fill_formula@1'],
        'additional_read_selectors' => [],
    ]);

    [$editor] = bindCapabilitiesDirectory($this);

    /** @var Office $office */
    $office = $this->app->make(Office::class);
    $res = $office->handle($editor, new OfficeRequest(
        version: 1,
        operation: OfficeOperation::Read,
        input: (object) [
            'resource_id' => 'book-17',
            'selector' => (object) [
                'kind' => 'sheet_range',
                'sheet_id' => 'budget',
                'range' => 'E2:E3',
            ],
        ],
    ));

    expect($res->ok)->toBeFalse()
        ->and($res->errorCode?->value)->toBe('unsupported_content');
});

test('Commit and DefaultProposalApprovalPolicy check command requiredPermission so Commenter-only actors succeed without edit grant', function (): void {
    config()->set('vaulter-ai.profiles.commenter_test', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => ['text.comment_probe@1'],
        'revision' => 'rev-comment-1',
    ]);

    $directory = new InMemoryResourceDirectory;
    $doc = new ResourceEntry('doc-comment-1', ResourceType::Text, 'Contract', 'snapshot');
    $directory->put('61', 'default', 'user/commenter', $doc, ['view', 'comment']);
    $directory->put('61', 'default', 'user/reader', $doc, ['view']);
    app()->instance(ResourceDirectory::class, $directory);

    $registry = new OfficeRegistry;
    $registry->registerCommand(new class implements OfficeCommand
    {
        public function descriptor(): CommandDescriptor
        {
            return new CommandDescriptor(
                command: 'text.comment_probe@1',
                name: 'text.comment_probe',
                version: 1,
                resourceType: ResourceType::Text,
                effect: 'single_resource_write',
                inputSchema: (object) ['type' => 'object'],
                verification: 'comment_persisted',
                requiredPermission: 'comment',
            );
        }

        public function prepare(CallContext $context, ResourceEntry $resource, ReadTokenRecord $token, stdClass $arguments): PreparedPlan
        {
            throw new LogicException('Not called in direct commit test');
        }
    });
    $registry->registerOwner('text.comment_probe@1', 'snapshot', new class implements CommandOwner
    {
        public function key(): string
        {
            return 'test.comment_owner@1';
        }

        public function supports(string $command, ?string $writeMode = null): bool
        {
            return $command === 'text.comment_probe@1';
        }

        public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
        {
            return new CommandOutcome($scope->commandId, 'committed', 'rcpt-comment-1', new Marker(1, 2));
        }

        public function status(CommandScope $scope): CommandOutcome
        {
            return new CommandOutcome($scope->commandId, 'committed', 'rcpt-comment-1', new Marker(1, 2));
        }

        public function verify(CallContext $context, string $resourceId, string $receiptId, string $mode): stdClass
        {
            return (object) ['outcome' => 'passed'];
        }
    });
    app()->instance(OfficeRegistry::class, $registry);
    app()->forgetInstance(ProposalApprovalPolicy::class);
    app()->forgetInstance(ResolveProposal::class);
    app()->forgetInstance(Commit::class);

    $commenter = new CallContext('61', 'default', 'user/commenter', 'commenter_test', '1');
    $reader = new CallContext('61', 'default', 'user/reader', 'commenter_test', '1');

    $proposalId = '019a0000-0000-7000-8000-00000000a111';
    $digest = str_repeat('b', 64);
    $plan = new PreparedPlan(
        proposalId: $proposalId,
        command: 'text.comment_probe@1',
        resourceId: 'doc-comment-1',
        base: new Marker(1, 1),
        approval: ApprovalMode::Human,
        summary: 'Add comment',
        targets: ['p1'],
        expiresAt: '2099-01-01T00:00:00Z',
        digest: $digest,
        ownerKey: 'test.comment_owner@1',
    );
    $stored = new StoredProposal(
        plan: $plan,
        decision: 'approved',
        policyRevision: 'rev-comment-1',
        hasPayload: true,
        tenantId: '61',
        projectScope: 'default',
    );

    /** @var ProposalApprovalPolicy $approvalPolicy */
    $approvalPolicy = app()->make(ProposalApprovalPolicy::class);
    expect($approvalPolicy->canApprove($commenter, $doc, $stored))->toBeTrue()
        ->and($approvalPolicy->canApprove($reader, $doc, $stored))->toBeFalse();

    /** @var ReadTokens $tokens */
    $tokens = app()->make(ReadTokens::class);
    $rawToken = $tokens->issue(
        $commenter,
        'doc-comment-1',
        new ReadPage(
            marker: new Marker(1, 1),
            data: (object) ['kind' => 'text_block', 'block_id' => 'p1'],
            truncated: false,
            nextCursor: null,
            selectorKind: 'text_block',
            schemaRevision: '1',
            completeScope: true,
        ),
        3600,
    );
    $tokenRecord = $tokens->verify($commenter, $rawToken, 'doc-comment-1');

    Bus::fake([DispatchApprovedCommand::class]);

    /** @var Proposals $proposals */
    $proposals = app()->make(Proposals::class);
    $proposals->store($commenter, $tokenRecord, $plan, 'rev-comment-1');
    app()->make(ResolveProposal::class)->resolve(
        new CommandScope($commenter, 'doc-comment-1', 'dec-cmd-1'),
        $proposalId,
        $digest,
        $commenter,
        true,
    );

    /** @var Commit $commit */
    $commit = app()->make(Commit::class);
    $resp = $commit->handle($commenter, new OfficeRequest(1, OfficeOperation::Commit, (object) [
        'resource_id' => 'doc-comment-1',
        'command_id' => 'dec-cmd-1',
        'proposal_id' => $proposalId,
        'digest' => $digest,
    ]));

    expect($resp->ok)->toBeTrue()
        ->and($resp->result->receipt_id ?? null)->toBe('rcpt-comment-1');
});

test('AI01 host-capabilities fixture keeps D1 and D2 isolated in both orders and versions catalog by policy revision', function (): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/host-capabilities.json'), true, flags: JSON_THROW_ON_ERROR);
    config()->set('vaulter-ai.profiles.default', $fixture['profile']);

    $directory = new InMemoryResourceDirectory;
    $d1 = new ResourceEntry('D1', ResourceType::Text, 'Editable contract', 'snapshot');
    $d2 = new ResourceEntry('D2', ResourceType::Text, 'Read-only memo', 'snapshot');
    $directory->put('61', 'default', 'user/mixed', $d1, $fixture['resources']['D1']['permissions']);
    $directory->put('61', 'default', 'user/mixed', $d2, $fixture['resources']['D2']['permissions']);
    app()->instance(ResourceDirectory::class, $directory);
    app()->instance(CommandWriteCapability::class, new class implements CommandWriteCapability
    {
        public function canWrite(CallContext $context, ResourceEntry $resource, CommandDescriptor $descriptor): bool
        {
            return true;
        }
    });

    $ctx = new CallContext('61', 'default', 'user/mixed', 'default', '1');
    $caps = $this->app->make(OfficeCapabilities::class);
    foreach ($fixture['orders'] as $order) {
        $results = [];
        foreach ($order as $id) {
            $results[$id] = $caps->forResource($ctx, $id);
        }
        expect($results['D1']['read_only'])->toBeFalse()
            ->and($results['D1']['operations'])->toContain('office.prepare')
            ->and($results['D2']['read_only'])->toBeTrue()
            ->and($results['D2']['commands'])->toBe([])
            ->and($results['D2']['operations'])->not->toContain('office.prepare');
    }

    $v1 = $caps->catalogVersion($caps->forResource($ctx, 'D1'), 'rev-1');
    $v2 = $caps->catalogVersion($caps->forResource($ctx, 'D1'), 'rev-2');
    expect($v1)->not->toBe($v2);
});

test('OfficeCapabilities only advertises pdf_page and html_section when enabled in profile and backed by an active reader', function (): void {
    $directory = new InMemoryResourceDirectory;
    $pdf = new ResourceEntry('pdf-1', ResourceType::Pdf, 'Spec.pdf', 'read_only');
    $html = new ResourceEntry('html-1', ResourceType::Html, 'Terms.html', 'read_only');
    $directory->put('61', 'default', 'user/1', $pdf, ['view']);
    $directory->put('61', 'default', 'user/1', $html, ['view']);
    app()->instance(ResourceDirectory::class, $directory);

    $registry = $this->freshRegistry();
    $registry->registerReader(new PdfPageReader(static fn (): array => [
        'text' => 'Page 1',
        'revision_id' => 'r1',
        'page' => 1,
        'tenant_id' => '61',
        'generation' => 1,
        'position' => 1,
        'subject' => 'user/1',
        'resource_id' => 'pdf-1',
    ]));
    $registry->registerReader(new HtmlSectionReader(static fn (): array => [
        'text' => 'Terms',
        'revision_id' => 'r1',
        'section_id' => 's1',
        'tenant_id' => '61',
        'generation' => 1,
        'position' => 1,
        'subject' => 'user/1',
        'resource_id' => 'html-1',
    ]));

    config()->set('vaulter-ai.profiles.no_optin', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => [],
        'additional_read_selectors' => [],
    ]);
    config()->set('vaulter-ai.profiles.with_optin', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => [],
        'additional_read_selectors' => ['pdf_page', 'html_section'],
    ]);

    $caps = $this->app->make(OfficeCapabilities::class);
    $office = $this->app->make(Office::class);

    $disabledCtx = new CallContext('61', 'default', 'user/1', 'no_optin', '1');
    expect($caps->forResource($disabledCtx, 'pdf-1')['selectors'])->toBe([])
        ->and($caps->forResource($disabledCtx, 'pdf-1')['operations'])->not->toContain('office.read')
        ->and($caps->forResource($disabledCtx, 'html-1')['selectors'])->toBe([])
        ->and($caps->forProfile($disabledCtx)['selectors'])->toBe([]);

    // Matches Read.php: reading pdf_page when disabled in profile rejects with unsupported_content.
    $deniedRead = $office->handle($disabledCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'pdf-1',
        'selector' => (object) ['kind' => 'pdf_page', 'page' => 1, 'revision_id' => 'r1', 'selection_id' => 'sel-1'],
    ]));
    expect($deniedRead->ok)->toBeFalse()
        ->and($deniedRead->errorCode)->toBe(ErrorCode::UnsupportedContent);

    $enabledCtx = new CallContext('61', 'default', 'user/1', 'with_optin', '1');
    expect($caps->forResource($enabledCtx, 'pdf-1')['selectors'])->toBe(['pdf_page'])
        ->and($caps->forResource($enabledCtx, 'pdf-1')['operations'])->toContain('office.read')
        ->and($caps->forResource($enabledCtx, 'html-1')['selectors'])->toBe(['html_section']);

    $allowedRead = $office->handle($enabledCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'pdf-1',
        'selector' => (object) ['kind' => 'pdf_page', 'page' => 1, 'revision_id' => 'r1', 'selection_id' => 'sel-1'],
    ]));
    expect($allowedRead->ok)->toBeTrue();

    $htmlRead = $office->handle($enabledCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'html-1',
        'selector' => (object) ['kind' => 'html_section', 'section_id' => 's1', 'revision_id' => 'r1', 'selection_id' => 'sel-1'],
    ]));
    expect($htmlRead->ok)->toBeTrue();
});

test('CompositeResourceDirectory merges candidates, deduplicates IDs, and short-circuits batch ACL lookups', function (): void {
    $ctx = new CallContext('t1', 'p1', 'user/1');
    $docs = new InMemoryResourceDirectory;
    $mail = new InMemoryResourceDirectory;
    $docs->put('t1', 'p1', 'user/1', new ResourceEntry('doc-1', ResourceType::Text, 'Contract'), ['view', 'edit']);
    $mail->put('t1', 'p1', 'user/1', new ResourceEntry('doc-1', ResourceType::Mail, 'Contract Shadow'), ['view']);
    $mail->put('t1', 'p1', 'user/1', new ResourceEntry('mb-1', ResourceType::Mail, 'Contract Thread'), ['view']);

    $composite = new CompositeResourceDirectory([$docs, $mail]);
    $candidates = $composite->searchCandidates($ctx, 'Contract', null, 2);
    expect(array_map(static fn (ResourceEntry $e): string => $e->resourceId, $candidates))->toBe(['doc-1', 'mb-1'])
        ->and($candidates[0]->resourceType)->toBe(ResourceType::Text)
        ->and($composite->supportsPublishedCopies())->toBeFalse()
        ->and($composite->filterPublished($ctx, ['doc-1'], 'Contract'))->toBe([])
        ->and($composite->findAccessible($ctx, 'mb-1')?->resourceType)->toBe(ResourceType::Mail)
        ->and(array_keys($composite->filterAccessible($ctx, ['doc-1', 'mb-1', 'missing'])))->toEqualCanonicalizing(['doc-1', 'mb-1']);
});

test('ChatWorkspaceController rejects oversized request bodies with HTTP 413 RFC 9457 problem+json', function (): void {
    config()->set('vaulter-ai.chat.max_body_bytes', 256);
    bindCapabilitiesDirectory($this);

    $hugePayload = json_encode(['resource_ids' => ['doc-1'], 'padding' => str_repeat('x', 512)], JSON_THROW_ON_ERROR);
    $res = $this->withHeaders([
        'Authorization' => 'Bearer editor-token',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
    ])->call('POST', '/office/chat/sessions', [], [], [], [], $hugePayload);

    $res->assertStatus(413)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 413)
        ->assertJsonPath('code', 'payload_too_large');
    expect($res->headers->get('Cache-Control'))->toContain('no-store');
});

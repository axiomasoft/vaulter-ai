<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Documents\Rules\CommentAnchorBounds;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

test('text.add_comment@1 works for Commenter-only actors in snapshot and journal modes with citations and idempotency', function (): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '61');
    Config::set('vaulter-ai-sheets.default_tenant_id', '61');
    Config::set('vaulter-ai.profiles.comment_profile', [
        'executor' => 'agentools',
        'commands' => ['text.replace_exact@1', AddComment::COMMAND],
        'approval' => 'human',
        'revision' => 'rev-comment-1',
    ]);

    $fixture = new TextCommandFixture($this->app, automatic: false);
    $sheetFixture = new SheetCommandFixture($this->app, automatic: true);
    $sheetDrive = $sheetFixture->drive;
    $sheetNode = $sheetFixture->node;

    $commenter = TestActor::query()->create(['name' => 'Commenter', 'email' => 'commenter-cmd@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($commenter), RoleRegistry::COMMENTER));
    $sheetGrant = $sheetDrive->access()->grant($sheetDrive->root()->id, new GrantInput(Subject::ofModel($commenter), RoleRegistry::READER));

    $reader = TestActor::query()->create(['name' => 'Reader', 'email' => 'reader-cmd@example.test']);
    $fixture->drive->access()->grant($fixture->drive->root()->id, new GrantInput(Subject::ofModel($reader), RoleRegistry::READER));

    $commenterCtx = new CallContext(
        '61', 'default', 'user/'.$commenter->getKey(), 'comment_profile',
        driveId: null, actor: $commenter,
    );
    $this->app->instance(ApprovedCommandContextResolver::class, new class($commenterCtx) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $ctx) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $this->ctx->tenantId === $tenantId ? $this->ctx : null;
        }
    });
    $readerCtx = new CallContext(
        '61', 'default', 'user/'.$reader->getKey(), 'comment_profile',
        driveId: $fixture->drive->snapshot()->id, actor: $reader,
    );

    /** @var Office $office */
    $office = $this->app->make(Office::class);

    // Reader cannot describe or prepare text.add_comment@1.
    expect($office->handle($readerCtx, new OfficeRequest(1, OfficeOperation::Describe, (object) [
        'resource_id' => $fixture->node->id,
        'command' => AddComment::COMMAND,
    ]))->errorCode)->toBe(ErrorCode::ResourceUnavailable);

    // Commenter can describe and read.
    $desc = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Describe, (object) [
        'resource_id' => $fixture->node->id,
        'command' => AddComment::COMMAND,
    ]));
    expect($desc->ok)->toBeTrue()
        ->and($desc->result->command ?? null)->toBe(AddComment::COMMAND);

    $read = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => $fixture->node->id,
        'selector' => (object) ['kind' => 'text_block', 'block_id' => 'p42'],
    ]));
    expect($read->ok)->toBeTrue();
    $readToken = $read->result->read_token;

    $sheetMarker = $sheetFixture->catalog()['marker'];
    $validArgs = (object) [
        'block_id' => 'p42',
        'body' => 'Сверьте этот срок с таблицей расходов.',
        'excerpt' => '15 working days',
        'citation' => (object) [
            'kind' => 'sheet_ref',
            'resource_id' => $sheetNode->id,
            'sheet_id' => 'expenses',
            'table_id' => 'costs',
            'row_id' => 'r-telecom',
            'column_id' => 'actual',
            'revision_marker' => (object) [
                'generation' => $sheetMarker->generation,
                'position' => $sheetMarker->position,
            ],
            'display_value' => '120',
        ],
    ];

    // Each field fits its UTF-8 limit, but JSON escaping expands the combined anchor.
    $large = clone $validArgs;
    $large->excerpt = str_repeat("\x01", 2048);
    $large->citation = clone $validArgs->citation;
    $large->citation->display_value = str_repeat("\x01", 512);
    $large->citation->row_id = str_repeat("\x01", 255);
    expect(CommentAnchorBounds::error([
        'block_id' => $large->block_id,
        'excerpt' => $large->excerpt,
        'citation' => (array) $large->citation,
    ]))->not->toBeNull();
    expect($office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => $fixture->node->id,
        'command' => AddComment::COMMAND,
        'read_token' => $readToken,
        'arguments' => $large,
    ]))->errorCode)->toBe(ErrorCode::InvalidInput);

    // Prepare with cited sheet works.
    $prepare = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => $fixture->node->id,
        'command' => AddComment::COMMAND,
        'read_token' => $readToken,
        'arguments' => $validArgs,
    ]));
    expect($prepare->ok)->toBeTrue($prepare->errorCode?->value ?? '');
    $proposalId = $prepare->result->proposal_id;
    $digest = $prepare->result->digest;

    // Diff builder renders text_comment preview with citation.
    $workspace = $this->app->make(OfficeWorkspaceService::class);
    $shownProposal = $workspace->showProposal($commenterCtx, $proposalId);
    $listed = $workspace->listProposals($commenterCtx, $fixture->node->id);
    $matchingListed = array_values(array_filter($listed, static fn (array $p): bool => ($p['proposal_id'] ?? null) === $proposalId));
    expect($shownProposal['diff']['kind'] ?? null)->toBe('text_comment')
        ->and($shownProposal['diff']['block_id'] ?? null)->toBe('p42')
        ->and($shownProposal['diff']['citation']['kind'] ?? null)->toBe('sheet_ref')
        ->and($shownProposal['approval']['can_approve'] ?? null)->toBeTrue()
        ->and($matchingListed)->toHaveCount(1)
        ->and($matchingListed[0]['approval']['can_approve'] ?? null)->toBeTrue();

    // Reader fails to prepare.
    $readerRead = $office->handle($readerCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => $fixture->node->id,
        'selector' => (object) ['kind' => 'text_block', 'block_id' => 'p42'],
    ]));
    expect($office->handle($readerCtx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => $fixture->node->id,
        'command' => AddComment::COMMAND,
        'read_token' => $readerRead->result->read_token,
        'arguments' => (object) ['block_id' => 'p42', 'body' => 'Denied'],
    ]))->errorCode)->toBe(ErrorCode::ResourceUnavailable);

    // HTTP dispatch validator accepts text.add_comment@1 on POST /operations without mutating base schema.
    $this->app->instance(CallContextResolver::class, new class($commenterCtx) implements CallContextResolver
    {
        public function __construct(private readonly CallContext $ctx) {}

        public function resolve(Request $request): ?CallContext
        {
            return $request->bearerToken() === 'commenter-tok' ? $this->ctx : null;
        }
    });
    $this->withToken('commenter-tok')->postJson('/api/vaulter-ai/v1/operations', [
        'version' => 1,
        'operation' => 'office.prepare',
        'input' => [
            'resource_id' => $fixture->node->id,
            'command' => AddComment::COMMAND,
            'read_token' => $readToken,
            'arguments' => [
                'block_id' => 'p42',
                'body' => 'HTTP dispatch comment',
            ],
        ],
    ])->assertOk()->assertJsonPath('ok', true);

    // Approve & settle via workspace API, then verify idempotent commit replay & verification.
    $workspace->decideProposal($commenterCtx, $proposalId, $digest, true, 'dec-comment-1');

    $replay = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Commit, (object) [
        'resource_id' => $fixture->node->id,
        'proposal_id' => $proposalId,
        'digest' => $digest,
        'command_id' => 'dec-comment-1',
    ]));
    expect($replay->ok)->toBeTrue();
    $receiptId = $replay->result->receipt_id;

    $comments = Documents::comments($fixture->drive->actingAs($commenter))->list($fixture->node->id)->items;
    expect($comments)->toHaveCount(1);
    // Filter to the cited comment:
    $citedComments = array_values(array_filter($comments, static fn ($c): bool => ($c->anchor['citation']['resource_id'] ?? null) === $sheetNode->id));
    expect($citedComments)->toHaveCount(1)
        ->and($citedComments[0]->body)->toBe('Сверьте этот срок с таблицей расходов.')
        ->and($citedComments[0]->anchor['block_id'] ?? null)->toBe('p42')
        ->and($citedComments[0]->anchor['excerpt'] ?? null)->toBe('15 working days')
        ->and($citedComments[0]->anchor['citation']['display_value'] ?? null)->toBe('120');

    $verifyAtCommit = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Verify, (object) [
        'resource_id' => $fixture->node->id,
        'receipt_id' => $receiptId,
        'mode' => 'at_commit',
    ]));
    expect($verifyAtCommit->ok)->toBeTrue()
        ->and($verifyAtCommit->result->outcome ?? null)->toBe('passed');

    $verifyCurrent = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Verify, (object) [
        'resource_id' => $fixture->node->id,
        'receipt_id' => $receiptId,
        'mode' => 'current',
    ]));
    expect($verifyCurrent->ok)->toBeTrue()
        ->and($verifyCurrent->result->outcome ?? null)->toBe('passed');

    // Unauthorized cited sheet fails closed at prepare AND when revoked before commit.
    $sheetDrive->access()->revoke($sheetDrive->root()->id, $sheetGrant->id);
    $deniedPrepare = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => $fixture->node->id,
        'command' => AddComment::COMMAND,
        'read_token' => $readToken,
        'arguments' => $validArgs,
    ]));
    expect($deniedPrepare->ok)->toBeFalse()
        ->and($deniedPrepare->errorCode)->toBe(ErrorCode::ResourceUnavailable);

    // Grant, prepare, revoke before commit -> commit fails closed with 0 new comments.
    $tempGrant = $sheetDrive->access()->grant($sheetDrive->root()->id, new GrantInput(Subject::ofModel($commenter), RoleRegistry::READER));
    $revokedProp = $office->handle($commenterCtx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => $fixture->node->id,
        'command' => AddComment::COMMAND,
        'read_token' => $readToken,
        'arguments' => $validArgs,
    ]));
    expect($revokedProp->ok)->toBeTrue();
    $sheetDrive->access()->revoke($sheetDrive->root()->id, $tempGrant->id);

    $beforeRevokeCount = count(Documents::comments($fixture->drive->actingAs($commenter))->list($fixture->node->id)->items);
    expect(fn () => $workspace->decideProposal(
        $commenterCtx,
        $revokedProp->result->proposal_id,
        $revokedProp->result->digest,
        true,
        'dec-comment-revoked-sheet',
    ))->toThrow(OfficeException::class, 'Resource is unavailable.');
    // A withdrawn citation closes the preview and decision before dispatch.
    $afterRevokeCount = count(Documents::comments($fixture->drive->actingAs($commenter))->list($fixture->node->id)->items);
    expect($afterRevokeCount)->toBe($beforeRevokeCount);

    // Opt-in feature gate: base WireValidator rejects text.add_comment@1, patched WireValidator accepts it.
    $baseValidator = new WireValidator;
    $patchedValidator = $baseValidator->withFeatures(['text_comments']);
    $sampleMsg = json_decode(json_encode([
        'version' => 1,
        'operation' => 'office.prepare',
        'input' => [
            'resource_id' => $fixture->node->id,
            'command' => AddComment::COMMAND,
            'read_token' => $readToken,
            'arguments' => [
                'block_id' => 'p42',
                'body' => 'Schema check',
            ],
        ],
    ], JSON_THROW_ON_ERROR));
    expect($baseValidator->isValidMessage($sampleMsg))->toBeFalse()
        ->and($patchedValidator->isValidMessage($sampleMsg))->toBeTrue();
});

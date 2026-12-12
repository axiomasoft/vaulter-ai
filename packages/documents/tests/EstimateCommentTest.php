<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Actions\ResolveProposal;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Contracts\ProposalTargetCompatibility;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Workspace\EstimateComment;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\FixedClock;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

test('one reviewed estimate follows the stable pear line and never moves to a neighbouring paragraph', function (string $race): void {
    Config::set('vaulter-ai.profiles.estimates', ['commands' => [AddComment::COMMAND], 'approval' => 'human']);
    $text = new TextCommandFixture($this->app, automatic: false);
    $book = new SheetCommandFixture($this->app, seed: [
        'sheet_id' => 'expenses', 'table_id' => 'costs', 'first_data_row' => 2,
        'rows' => [
            ['row_id' => 'apples', 'plan' => 2, 'actual' => 10, 'delta' => null],
            ['row_id' => 'pears', 'plan' => 3, 'actual' => 5, 'delta' => null],
        ],
    ]);
    $actor = TestActor::query()->create(['name' => 'Reviewer', 'email' => 'estimate-reviewer@example.test']);
    $text->drive->access()->grant($text->drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::COMMENTER));
    $book->drive->access()->grant($book->drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::READER));
    $context = new CallContext('61', 'default', 'user/'.$actor->getKey(), 'estimates', actor: $actor);
    app()->instance(ApprovedCommandContextResolver::class, new class($context) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $context) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $this->context;
        }
    });
    $documents = Documents::in($book->drive->actingAs($book->actor));
    $before = $documents->snapshot($book->node, 'Initial estimate');
    $book->humanSetNumber('expenses', 3, 3, (object) ['number' => 5], 7);
    $book->humanInsertRowBefore('expenses', 'costs', 'apples', ['plan' => 0, 'actual' => 0]);
    $after = $documents->snapshot($book->node, 'Revised estimate');
    $original = $text->snapshot();
    $proposal = app(EstimateComment::class)->prepare(
        $context, $text->node->id, 'p42', $book->node->id, 'expenses', 'costs',
        ['apples', 'pears'], 'pears', 'plan', 'actual', $before->id, $after->id,
    )->result;
    $comments = fn (): array => Documents::comments($text->drive->actingAs($text->actor))->list($text->node->id)->items;
    $workspace = app(OfficeWorkspaceService::class);
    $show = fn (): array => $workspace->showProposal($context, $proposal->proposal_id);
    $preview = $show();
    expect($comments())->toBe([])
        ->and($preview['initiator'])->toBe($context->effectiveSubject)
        ->and($preview['approval']['can_approve'])->toBeTrue()
        ->and($preview['diff']['block_id'])->toBe('p42')
        ->and($preview['diff']['citation']['revision_id'])->toBe($after->id)
        ->and($preview['diff']['citation']['comparison'])->toMatchArray([
            'before_revision_id' => $before->id, 'quantity' => 3, 'before_price' => 5, 'price' => 7,
            'before_total' => 35, 'total' => 41, 'difference' => 6,
        ]);
    $approve = fn () => $workspace->decideProposal($context, $proposal->proposal_id, $proposal->digest, true, 'estimate-review');
    if ($race === 'expires_during_comparison') {
        $slow = new class($this->fixedClock) implements ProposalTargetCompatibility
        {
            public function __construct(private FixedClock $clock) {}

            public function incompatibility(CallContext $initiator, StoredProposal $proposal): ?ErrorCode
            {
                $this->clock->set($proposal->plan->expiresAt);

                return null;
            }
        };
        $resolver = $this->app->makeWith(ResolveProposal::class, ['compatibility' => $slow]);
        expect(fn () => $resolver->resolve(
            new CommandScope($context, $text->node->id, 'estimate-review'),
            $proposal->proposal_id, $proposal->digest, $context, true, workspace: true,
        ))->toThrow(OfficeException::class, ErrorCode::ProposalExpired->value);
        expect($show()['approval']['decision'])->toBe('pending')
            ->and($comments())->toBe([]);

        return;
    }
    if ($race !== 'none') {
        if ($race === 'price') {
            $book->humanSetNumber('expenses', 4, 3, (object) ['number' => 7], 9);
        } else {
            $body = $original->content->toArray();
            $body['content'] = array_values(array_filter($body['content'], static fn (array $block): bool => $block['attrs']['blockId'] !== 'p42'));
            Documents::in($text->drive)->update($text->node, $body, $original->stateVersion);
        }
        expect($show()['approval']['can_approve'])->toBeFalse()
            ->and($show()['compatibility']['state'])->toBe('conflict')
            ->and($approve)->toThrow(OfficeException::class)
            ->and($comments())->toBe([]);

        if ($race === 'price') {
            expect($show()['approval']['can_reject'])->toBeTrue();
            $declined = $workspace->decideProposal($context, $proposal->proposal_id, $proposal->digest, false);
            expect($declined['won'])->toBeTrue()
                ->and($declined['proposal']['approval']['decision'])->toBe('rejected')
                ->and($declined['proposal']['execution']['receipt_id'])->toBeNull()
                ->and($comments())->toBe([]);
        }

        return;
    }
    $approve();
    $commit = fn () => $text->call(OfficeOperation::Commit, $text->commitInput($proposal, 'estimate-review'), $context);
    $receipt = $commit()->result->receipt_id;
    expect($commit()->result->receipt_id)->toBe($receipt)
        ->and($comments())->toHaveCount(1)
        ->and($comments()[0]->anchor['citation']['row_id'])->toBe('pears')
        ->and($comments()[0]->anchor['citation']['value_digest'])->toHaveLength(64)
        ->and($comments()[0]->anchor['block_id'])->toBe('p42')
        ->and($comments()[0]->body)->toContain('35 до 41', '3 × (+2) = +6')
        ->and($text->snapshot()->content->toArray())->toBe($original->content->toArray());
    foreach (['at_commit', 'current'] as $mode) {
        expect($text->call(OfficeOperation::Verify, ['receipt_id' => $receipt, 'mode' => $mode], $context)->result->outcome)->toBe('passed');
    }
})->with(['none', 'price', 'deleted_block', 'expires_during_comparison']);

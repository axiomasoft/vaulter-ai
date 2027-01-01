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
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Core\Workspace\ProposalDiffBuilder;
use Vaulter\Ai\Slides\Commands\AddSlide;
use Vaulter\Ai\Slides\Commands\ReplaceSlideText;
use Vaulter\Ai\Slides\Commands\UpdateSlideNotes;
use Vaulter\Ai\Slides\Contracts\SlidesCommandExecutor;
use Vaulter\Ai\Slides\Contracts\SlidesSource;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeAdaptersTestCase;

uses(OfficeAdaptersTestCase::class);

function bindSlidesFixtures(object $test): array
{
    $source = new class implements SlidesSource
    {
        public string $shapeText = 'Revenue target: 15M';

        public string $notes = 'Initial speaker notes';

        public function readOutline(CallContext $context, ResourceEntry $resource, ?string $query, ?int $limit, ?string $cursor): array
        {
            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'generation' => 1,
                'position' => 2,
                'slides' => [
                    ['slide_id' => 's1', 'index' => 0, 'title' => 'Q4 Forecast', 'layout' => 'title_and_body', 'has_notes' => true],
                ],
            ];
        }

        public function readSlide(CallContext $context, ResourceEntry $resource, string $slideId): ?array
        {
            if ($slideId !== 's1') {
                return null;
            }

            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'slide_id' => 's1',
                'index' => 0,
                'title' => 'Q4 Forecast',
                'layout' => 'title_and_body',
                'generation' => 1,
                'position' => 2,
                'shapes' => [
                    ['shape_id' => 'sh1', 'type' => 'text_box', 'text' => $this->shapeText],
                ],
            ];
        }

        public function readNotes(CallContext $context, ResourceEntry $resource, string $slideId): ?array
        {
            if ($slideId !== 's1') {
                return null;
            }

            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'slide_id' => 's1',
                'notes' => $this->notes,
                'generation' => 1,
                'position' => 2,
            ];
        }

        public function searchCitations(CallContext $context, ResourceEntry $resource, string $query): array
        {
            return [
                ['slide_id' => 's1', 'shape_id' => 'sh1', 'snippet' => $this->shapeText],
            ];
        }
    };

    $executor = new class($source) implements SlidesCommandExecutor
    {
        public int $commits = 0;

        /** @var array<string, CommandOutcome> */
        private array $outcomes = [];

        public function __construct(private readonly object $source) {}

        public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
        {
            $this->commits++;
            if ($plan->command === ReplaceSlideText::COMMAND) {
                $this->source->shapeText = str_replace(
                    (string) $plan->preconditions['expected'],
                    (string) $plan->preconditions['replacement'],
                    $this->source->shapeText,
                );
            } elseif ($plan->command === UpdateSlideNotes::COMMAND) {
                $this->source->notes = (string) $plan->preconditions['notes'];
            }

            $outcome = new CommandOutcome($scope->commandId, 'committed', 'rcpt-slides-'.$this->commits, new Marker(1, 3));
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
                'marker' => (object) ['generation' => 1, 'position' => 3],
                'checks' => [
                    (object) ['name' => 'slide_text_exact', 'passed' => true, 'actual' => $this->source->shapeText],
                ],
            ];
        }
    };

    $directory = new InMemoryResourceDirectory;
    $entry = new ResourceEntry('deck-1', ResourceType::Slides, 'Q4 Board Deck', 'snapshot');
    $directory->put('t1', 'p1', 'user/editor', $entry, ['view', 'edit']);
    $directory->put('t1', 'p1', 'user/reader', $entry, ['view']);

    app()->instance(SlidesSource::class, $source);
    app()->instance(SlidesCommandExecutor::class, $executor);
    app()->instance(ResourceDirectory::class, $directory);
    app()->forgetScopedInstances();

    Config::set('vaulter-ai.profiles.slides_human', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => [ReplaceSlideText::COMMAND, UpdateSlideNotes::COMMAND, AddSlide::COMMAND],
        'additional_read_selectors' => ['search_citations'],
    ]);
    Config::set('vaulter-ai.profiles.slides_auto', [
        'executor' => 'laravel-ai',
        'approval' => 'automatic',
        'commands' => [ReplaceSlideText::COMMAND],
    ]);

    $editorCtx = new CallContext('t1', 'p1', 'user/editor', 'slides_human', '1');
    app()->instance(ApprovedCommandContextResolver::class, new class($editorCtx) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $ctx) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $this->ctx->tenantId === $tenantId ? $this->ctx : null;
        }
    });

    return [
        $editorCtx,
        new CallContext('t1', 'p1', 'user/reader', 'slides_human', '1'),
        $source,
        $executor,
    ];
}

test('Updating speaker notes rejects a slide_detail read of the same slide', function (): void {
    [$editor] = bindSlidesFixtures($this);
    $office = $this->app->make(Office::class);
    $detail = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'deck-1',
        'selector' => (object) ['kind' => 'slide_detail', 'slide_id' => 's1'],
    ]));
    expect($detail->ok)->toBeTrue();

    $prep = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'deck-1',
        'command' => UpdateSlideNotes::COMMAND,
        'read_token' => $detail->result->read_token,
        'arguments' => (object) ['slide_id' => 's1', 'notes' => 'Updated talking points'],
    ]));
    expect($prep->ok)->toBeFalse()
        ->and($prep->errorCode)->toBe(ErrorCode::PreconditionFailed);
});

test('Slides adapter survives Octane scoped flushes, reads all selectors, cites search, and executes human-gated mutations end to end', function (): void {
    [$editor, $reader, $source, $executor] = bindSlidesFixtures($this);

    // Octane request 1 -> flush scoped instances -> request 2: reader & commands remain wired.
    expect($this->app->make(OfficeRegistry::class)->reader(ResourceType::Slides))->not->toBeNull();
    $this->app->forgetScopedInstances();
    expect($this->app->make(OfficeRegistry::class)->reader(ResourceType::Slides))->not->toBeNull();

    // Capabilities reflect slides selectors & human-gated commands for editor, read-only for reader.
    $caps = $this->app->make(OfficeCapabilities::class);
    $editorCaps = $caps->forResource($editor, 'deck-1');
    expect($editorCaps['resource_type'])->toBe('slides')
        ->and($editorCaps['selectors'])->toBe(['slides_outline', 'slide_detail', 'slide_notes'])
        ->and($editorCaps['commands'])->toBe([ReplaceSlideText::COMMAND, UpdateSlideNotes::COMMAND, AddSlide::COMMAND])
        ->and($editorCaps['approval'])->toBe('human');

    $readerCaps = $caps->forResource($reader, 'deck-1');
    expect($readerCaps['read_only'])->toBeTrue()
        ->and($readerCaps['commands'])->toBe([]);

    $office = $this->app->make(Office::class);
    $validator = $this->app->make(WireValidator::class)->withFeatures(['slides', 'search_citations']);

    // Search with citations validates against patched schema.
    $search = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Search, (object) [
        'query' => 'Board',
        'resource_type' => 'slides',
    ]));
    expect($search->ok)->toBeTrue()
        ->and($validator->isValidMessage($search->toStdClass()))->toBeTrue()
        ->and($search->result->items[0]->matches[0]->kind ?? null)->toBe('slides_slide');

    // Read outline, slide detail, and notes.
    $outline = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'deck-1',
        'selector' => (object) ['kind' => 'slides_outline'],
    ]));
    expect($outline->ok)->toBeTrue()
        ->and($validator->isValidMessage($outline->toStdClass()))->toBeTrue();

    $detail = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'deck-1',
        'selector' => (object) ['kind' => 'slide_detail', 'slide_id' => 's1'],
    ]));
    expect($detail->ok)->toBeTrue()
        ->and($validator->isValidMessage($detail->toStdClass()))->toBeTrue();

    $notes = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'deck-1',
        'selector' => (object) ['kind' => 'slide_notes', 'slide_id' => 's1'],
    ]));
    expect($notes->ok)->toBeTrue()
        ->and($validator->isValidMessage($notes->toStdClass()))->toBeTrue();

    // Automatic approval profile is strictly rejected.
    $autoCtx = new CallContext('t1', 'p1', 'user/editor', 'slides_auto', '1');
    $autoRead = $office->handle($autoCtx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'deck-1',
        'selector' => (object) ['kind' => 'slide_detail', 'slide_id' => 's1'],
    ]));
    $autoPrep = $office->handle($autoCtx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'deck-1',
        'command' => ReplaceSlideText::COMMAND,
        'read_token' => $autoRead->result->read_token,
        'arguments' => (object) ['slide_id' => 's1', 'shape_id' => 'sh1', 'expected' => '15M', 'replacement' => '20M'],
    ]));
    expect($autoPrep->ok)->toBeFalse()
        ->and($autoPrep->errorCode)->toBe(ErrorCode::UnsupportedContent);

    // Prepare under human profile -> diff rendered via SlidesProposalDiffRenderer -> 0 commits before approval.
    $prep = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'deck-1',
        'command' => ReplaceSlideText::COMMAND,
        'read_token' => $detail->result->read_token,
        'arguments' => (object) ['slide_id' => 's1', 'shape_id' => 'sh1', 'expected' => '15M', 'replacement' => '20M'],
    ]));
    expect($prep->ok)->toBeTrue()
        ->and($prep->result->approval)->toBe('human')
        ->and($executor->commits)->toBe(0);

    $stored = $this->app->make(Proposals::class)->find($editor, 'deck-1', (string) $prep->result->proposal_id);
    $diff = $this->app->make(ProposalDiffBuilder::class)->build($stored);
    expect($diff)->toMatchArray([
        'kind' => 'slides_replace_text',
        'slide_id' => 's1',
        'shape_id' => 'sh1',
        'expected' => '15M',
        'replacement' => '20M',
    ]);

    // Direct commit before human approval is blocked with approval_required.
    $blockedCommit = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Commit, (object) [
        'resource_id' => 'deck-1',
        'proposal_id' => $prep->result->proposal_id,
        'digest' => $prep->result->digest,
        'command_id' => 'cmd-slide-1',
    ]));
    expect($blockedCommit->ok)->toBeFalse()
        ->and($blockedCommit->errorCode)->toBe(ErrorCode::ApprovalRequired)
        ->and($executor->commits)->toBe(0);

    // Human approves via OfficeWorkspaceService -> commits once -> verify passes.
    $decision = $this->app->make(OfficeWorkspaceService::class)->decideProposal(
        $editor,
        (string) $prep->result->proposal_id,
        (string) $prep->result->digest,
        true,
    );
    expect($decision['won'])->toBeTrue()
        ->and($executor->commits)->toBe(1)
        ->and($source->shapeText)->toBe('Revenue target: 20M');

    $receiptId = (string) $decision['proposal']['execution']['receipt_id'];
    $verify = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Verify, (object) [
        'resource_id' => 'deck-1',
        'receipt_id' => $receiptId,
        'mode' => 'at_commit',
    ]));
    expect($verify->ok)->toBeTrue()
        ->and($verify->result->outcome)->toBe('passed');

    // Also prepare slides.update_notes@1 and slides.add_slide@1 cleanly.
    $notesPrep = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'deck-1',
        'command' => UpdateSlideNotes::COMMAND,
        'read_token' => $notes->result->read_token,
        'arguments' => (object) ['slide_id' => 's1', 'notes' => 'Updated talking points'],
    ]));
    $addPrep = $office->handle($editor, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'deck-1',
        'command' => AddSlide::COMMAND,
        'read_token' => $outline->result->read_token,
        'arguments' => (object) ['title' => 'Appendix', 'layout' => 'blank', 'after_slide_id' => 's1'],
    ]));
    expect($notesPrep->ok)->toBeTrue()
        ->and($addPrep->ok)->toBeTrue();

    $notesProposal = $this->app->make(Proposals::class)->find($editor, 'deck-1', (string) $notesPrep->result->proposal_id);
    expect($this->app->make(ProposalDiffBuilder::class)->build($notesProposal))->toMatchArray([
        'previous_notes' => 'Initial speaker notes',
        'notes' => 'Updated talking points',
    ]);
});

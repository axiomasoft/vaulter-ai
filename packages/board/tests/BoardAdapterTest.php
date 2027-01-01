<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Board\Commands\AddBoardNode;
use Vaulter\Ai\Board\Commands\ConnectBoardNodes;
use Vaulter\Ai\Board\Commands\UpdateBoardNode;
use Vaulter\Ai\Board\Contracts\BoardCommandExecutor;
use Vaulter\Ai\Board\Contracts\BoardSource;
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
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\OfficeAdaptersTestCase;

uses(OfficeAdaptersTestCase::class);

beforeEach(function (): void {
    $source = new class implements BoardSource
    {
        public function readOutline(CallContext $context, ResourceEntry $resource, ?string $query, ?int $limit, ?string $cursor): array
        {
            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'generation' => 1,
                'position' => 1,
                'node_count' => 2,
                'edge_count' => 1,
                'frames' => [
                    ['frame_id' => 'f1', 'title' => 'Architecture', 'node_count' => 2],
                ],
            ];
        }

        public function readFrame(CallContext $context, ResourceEntry $resource, string $frameId): ?array
        {
            if ($frameId !== 'f1') {
                return null;
            }

            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'frame_id' => 'f1',
                'title' => 'Architecture',
                'generation' => 1,
                'position' => 1,
                'nodes' => [
                    ['node_id' => 'n1', 'type' => 'sticky', 'label' => 'API Gateway', 'x' => 10, 'y' => 20, 'width' => 200, 'height' => 100],
                    ['node_id' => 'n2', 'type' => 'shape', 'label' => 'Worker', 'x' => 300, 'y' => 20, 'width' => 200, 'height' => 100],
                ],
                'edges' => [
                    ['edge_id' => 'e1', 'from_node_id' => 'n1', 'to_node_id' => 'n2', 'label' => 'dispatches'],
                ],
            ];
        }

        public function searchCitations(CallContext $context, ResourceEntry $resource, string $query): array
        {
            return [
                ['node_id' => 'n1', 'frame_id' => 'f1', 'snippet' => 'API Gateway'],
            ];
        }
    };

    $executor = new class implements BoardCommandExecutor
    {
        public int $commits = 0;

        /** @var array<string, CommandOutcome> */
        private array $outcomes = [];

        public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
        {
            $this->commits++;
            $outcome = new CommandOutcome($scope->commandId, 'committed', 'rcpt-board-'.$this->commits, new Marker(1, 2));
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
                    (object) ['name' => 'board_node_present', 'passed' => true, 'actual' => 'n3'],
                ],
            ];
        }
    };

    $directory = new InMemoryResourceDirectory;
    $directory->put('t1', 'p1', 'user/editor', new ResourceEntry('board-1', ResourceType::Board, 'System Map', 'snapshot'), ['view', 'edit']);

    $this->app->instance(BoardSource::class, $source);
    $this->app->instance(BoardCommandExecutor::class, $executor);
    $this->app->instance(ResourceDirectory::class, $directory);
    $this->app->forgetScopedInstances();

    Config::set('vaulter-ai.profiles.board_human', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => [AddBoardNode::COMMAND, UpdateBoardNode::COMMAND, ConnectBoardNodes::COMMAND],
        'additional_read_selectors' => ['search_citations'],
    ]);

    $ctx = new CallContext('t1', 'p1', 'user/editor', 'board_human', '1');
    $this->app->instance(ApprovedCommandContextResolver::class, new class($ctx) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $ctx) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $this->ctx->tenantId === $tenantId ? $this->ctx : null;
        }
    });
    $this->ctx = $ctx;
    $this->executor = $executor;
});

test('Connecting board nodes requires a frame read covering both endpoints', function (array $selector, string $from, string $to): void {
    $office = $this->app->make(Office::class);
    $read = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'board-1',
        'selector' => (object) $selector,
    ]));
    expect($read->ok)->toBeTrue();

    $prep = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'board-1',
        'command' => ConnectBoardNodes::COMMAND,
        'read_token' => $read->result->read_token,
        'arguments' => (object) ['from_node_id' => $from, 'to_node_id' => $to],
    ]));
    expect($prep->ok)->toBeFalse()
        ->and($prep->errorCode)->toBe(ErrorCode::PreconditionFailed);
})->with([
    'outline without node IDs' => [['kind' => 'board_outline'], 'n1', 'n2'],
    'unread source' => [['kind' => 'board_frame', 'frame_id' => 'f1'], 'n3', 'n2'],
    'unread destination' => [['kind' => 'board_frame', 'frame_id' => 'f1'], 'n1', 'n3'],
]);

test('Board adapter handles Octane flush, reads outline/frame, citations, and human-gated node/edge commands', function (): void {
    $ctx = $this->ctx;
    $executor = $this->executor;
    expect($this->app->make(OfficeRegistry::class)->reader(ResourceType::Board))->not->toBeNull();
    $this->app->forgetScopedInstances();
    expect($this->app->make(OfficeRegistry::class)->reader(ResourceType::Board))->not->toBeNull();

    $caps = $this->app->make(OfficeCapabilities::class)->forResource($ctx, 'board-1');
    expect($caps['selectors'])->toBe(['board_outline', 'board_frame'])
        ->and($caps['commands'])->toBe([AddBoardNode::COMMAND, UpdateBoardNode::COMMAND, ConnectBoardNodes::COMMAND]);

    $office = $this->app->make(Office::class);
    $validator = $this->app->make(WireValidator::class)->withFeatures(['board', 'search_citations']);

    $search = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Search, (object) [
        'query' => 'System',
        'resource_type' => 'board',
    ]));
    expect($search->ok)->toBeTrue()
        ->and($validator->isValidMessage($search->toStdClass()))->toBeTrue()
        ->and($search->result->items[0]->matches[0]->kind ?? null)->toBe('board_node');

    $frame = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'board-1',
        'selector' => (object) ['kind' => 'board_frame', 'frame_id' => 'f1'],
    ]));
    expect($frame->ok)->toBeTrue()
        ->and($validator->isValidMessage($frame->toStdClass()))->toBeTrue();

    // Self-loop connection rejected.
    $selfLoop = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'board-1',
        'command' => ConnectBoardNodes::COMMAND,
        'read_token' => $frame->result->read_token,
        'arguments' => (object) ['from_node_id' => 'n1', 'to_node_id' => 'n1'],
    ]));
    expect($selfLoop->ok)->toBeFalse()
        ->and($selfLoop->errorCode)->toBe(ErrorCode::InvalidInput);

    // Add node + human approval + commit + verify.
    $prep = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'board-1',
        'command' => AddBoardNode::COMMAND,
        'read_token' => $frame->result->read_token,
        'arguments' => (object) ['node_type' => 'sticky', 'label' => 'Queue', 'frame_id' => 'f1', 'x' => 150, 'y' => 250],
    ]));
    expect($prep->ok)->toBeTrue()
        ->and($executor->commits)->toBe(0);

    $stored = $this->app->make(Proposals::class)->find($ctx, 'board-1', (string) $prep->result->proposal_id);
    expect($this->app->make(ProposalDiffBuilder::class)->build($stored))->toMatchArray([
        'kind' => 'board_add_node',
        'node_type' => 'sticky',
        'label' => 'Queue',
    ]);

    $decision = $this->app->make(OfficeWorkspaceService::class)->decideProposal(
        $ctx,
        (string) $prep->result->proposal_id,
        (string) $prep->result->digest,
        true,
    );
    expect($decision['won'])->toBeTrue()
        ->and($executor->commits)->toBe(1);

    $verify = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Verify, (object) [
        'resource_id' => 'board-1',
        'receipt_id' => $decision['proposal']['execution']['receipt_id'],
        'mode' => 'at_commit',
    ]));
    expect($verify->ok)->toBeTrue()
        ->and($verify->result->outcome)->toBe('passed');

    // Update node and connect nodes prepare cleanly.
    $upd = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'board-1',
        'command' => UpdateBoardNode::COMMAND,
        'read_token' => $frame->result->read_token,
        'arguments' => (object) ['node_id' => 'n1', 'label' => 'Edge Gateway'],
    ]));
    $conn = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'board-1',
        'command' => ConnectBoardNodes::COMMAND,
        'read_token' => $frame->result->read_token,
        'arguments' => (object) ['from_node_id' => 'n2', 'to_node_id' => 'n1', 'label' => 'ack'],
    ]));
    expect($upd->ok)->toBeTrue()->and($conn->ok)->toBeTrue();
});

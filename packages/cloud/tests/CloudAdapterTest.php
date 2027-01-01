<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Cloud\Commands\CreateCloudFolder;
use Vaulter\Ai\Cloud\Commands\RenameCloudNode;
use Vaulter\Ai\Cloud\Contracts\CloudCommandExecutor;
use Vaulter\Ai\Cloud\Contracts\CloudSource;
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
    $host = new class implements CloudCommandExecutor, CloudSource
    {
        public int $generation = 7;

        public int $position = 12;

        public array $nodes = [
            'dir-contracts' => ['node_id' => 'dir-contracts', 'parent_id' => 'root-1', 'name' => 'Contracts', 'kind' => 'folder', 'mime_type' => null, 'size_bytes' => 0],
            'file-1' => ['node_id' => 'file-1', 'parent_id' => 'dir-contracts', 'name' => 'MSA.pdf', 'kind' => 'file', 'mime_type' => 'application/pdf', 'size_bytes' => 42000],
        ];

        public int $commits = 0;

        /** @var array<string, CommandOutcome> */
        private array $outcomes = [];

        public function readFolderTree(CallContext $context, ResourceEntry $resource, ?string $folderId, int $depth, ?int $limit, ?string $cursor): array
        {
            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'root_folder_id' => $folderId ?? 'root-1',
                'generation' => $this->generation,
                'position' => $this->position,
                'nodes' => array_values($this->nodes),
            ];
        }

        public function readNodeMeta(CallContext $context, ResourceEntry $resource, string $nodeId): ?array
        {
            $node = $this->nodes[$nodeId] ?? null;
            if ($node === null) {
                return null;
            }

            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'node_id' => $nodeId,
                'parent_id' => $node['parent_id'],
                'parent_name' => $this->nodes[$node['parent_id']]['name'] ?? null,
                'name' => $node['name'],
                'node_kind' => $node['kind'],
                'mime_type' => $node['mime_type'],
                'size_bytes' => $node['size_bytes'],
                'updated_at' => '2026-12-20T10:00:00Z',
                'generation' => $this->generation,
                'position' => $this->position,
            ];
        }

        public function searchCitations(CallContext $context, ResourceEntry $resource, string $query): array
        {
            return [
                ['node_id' => 'file-1', 'path' => '/Contracts/MSA.pdf', 'snippet' => 'MSA.pdf'],
            ];
        }

        public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
        {
            if (isset($this->outcomes[$scope->commandId])) {
                return $this->outcomes[$scope->commandId];
            }

            $node = $this->nodes[$plan->targets[0]];
            $pre = $plan->preconditions;
            $parentKey = $plan->command === CreateCloudFolder::COMMAND ? 'previous_parent_id' : 'parent_id';
            if (! $plan->base->equals(new Marker($this->generation, $this->position))
                || ($pre['previous_name'] ?? null) !== $node['name']
                || ($pre['node_kind'] ?? null) !== $node['kind']
                || ($pre[$parentKey] ?? null) !== $node['parent_id']) {
                return $this->outcomes[$scope->commandId] = new CommandOutcome($scope->commandId, 'rejected', reason: ErrorCode::PreconditionFailed);
            }

            $this->commits++;
            $outcome = new CommandOutcome($scope->commandId, 'committed', 'rcpt-cloud-'.$this->commits, new Marker($this->generation, ++$this->position));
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
                'marker' => (object) ['generation' => $this->generation, 'position' => $this->position],
                'checks' => [
                    (object) ['name' => 'cloud_folder_present', 'passed' => true, 'actual' => '2026 Archive'],
                ],
            ];
        }
    };

    $directory = new InMemoryResourceDirectory;
    $directory->put('t1', 'p1', 'user/editor', new ResourceEntry('drive-1', ResourceType::Cloud, 'Team Cloud', 'snapshot'), ['view', 'edit']);

    $this->app->instance(CloudSource::class, $host);
    $this->app->instance(CloudCommandExecutor::class, $host);
    $this->app->instance(ResourceDirectory::class, $directory);
    $this->app->forgetScopedInstances();

    Config::set('vaulter-ai.profiles.cloud_human', [
        'executor' => 'laravel-ai',
        'approval' => 'human',
        'commands' => [CreateCloudFolder::COMMAND, RenameCloudNode::COMMAND],
        'additional_read_selectors' => ['search_citations'],
    ]);

    $ctx = new CallContext('t1', 'p1', 'user/editor', 'cloud_human', '1');
    $this->app->instance(ApprovedCommandContextResolver::class, new class($ctx) implements ApprovedCommandContextResolver
    {
        public function __construct(private readonly CallContext $ctx) {}

        public function resolve(string $tenantId, string $proposalId): ?CallContext
        {
            return $this->ctx->tenantId === $tenantId ? $this->ctx : null;
        }
    });
    $this->ctx = $ctx;
    $this->host = $host;
});

test('Cloud adapter handles Octane flush, reads folder tree and node meta, blocks path traversal, and commits after human approval', function (): void {
    $ctx = $this->ctx;
    $executor = $this->host;
    expect($this->app->make(OfficeRegistry::class)->reader(ResourceType::Cloud))->not->toBeNull();
    $this->app->forgetScopedInstances();
    expect($this->app->make(OfficeRegistry::class)->reader(ResourceType::Cloud))->not->toBeNull();

    $caps = $this->app->make(OfficeCapabilities::class)->forResource($ctx, 'drive-1');
    expect($caps['selectors'])->toBe(['cloud_folder_tree', 'cloud_node_meta'])
        ->and($caps['commands'])->toBe([CreateCloudFolder::COMMAND, RenameCloudNode::COMMAND]);

    $office = $this->app->make(Office::class);
    $validator = $this->app->make(WireValidator::class)->withFeatures(['cloud', 'search_citations']);

    $tree = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'drive-1',
        'selector' => (object) ['kind' => 'cloud_folder_tree', 'depth' => 2],
    ]));
    $meta = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'drive-1',
        'selector' => (object) ['kind' => 'cloud_node_meta', 'node_id' => 'file-1'],
    ]));
    expect($tree->ok)->toBeTrue()
        ->and($validator->isValidMessage($tree->toStdClass()))->toBeTrue()
        ->and($meta->ok)->toBeTrue()
        ->and($validator->isValidMessage($meta->toStdClass()))->toBeTrue();

    // Path traversal names are strictly rejected.
    foreach (['../escape', 'foo/bar', 'foo\\bar', '..', "bad\0name"] as $badName) {
        $bad = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
            'resource_id' => 'drive-1',
            'command' => CreateCloudFolder::COMMAND,
            'read_token' => $tree->result->read_token,
            'arguments' => (object) ['parent_id' => 'dir-contracts', 'name' => $badName],
        ]));
        expect($bad->ok)->toBeFalse()
            ->and($bad->errorCode)->toBe(ErrorCode::InvalidInput);
    }

    // Create folder -> diff rendered -> approve -> commit -> verify.
    $prep = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'drive-1',
        'command' => CreateCloudFolder::COMMAND,
        'read_token' => $tree->result->read_token,
        'arguments' => (object) ['parent_id' => 'dir-contracts', 'name' => '2026 Archive'],
    ]));
    expect($prep->ok)->toBeTrue()
        ->and($executor->commits)->toBe(0);

    $stored = $this->app->make(Proposals::class)->find($ctx, 'drive-1', (string) $prep->result->proposal_id);
    expect($stored->plan->preconditions)->toMatchArray([
        'parent_id' => 'dir-contracts',
        'previous_name' => 'Contracts',
        'node_kind' => 'folder',
        'previous_parent_id' => 'root-1',
    ])->and($stored->plan->summary)->toContain('Contracts', '2026 Archive');
    expect($this->app->make(ProposalDiffBuilder::class)->build($stored))->toMatchArray([
        'kind' => 'cloud_create_folder',
        'parent_id' => 'dir-contracts',
        'parent_name' => 'Contracts',
        'name' => '2026 Archive',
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
        'resource_id' => 'drive-1',
        'receipt_id' => $decision['proposal']['execution']['receipt_id'],
        'mode' => 'at_commit',
    ]));
    expect($verify->ok)->toBeTrue()
        ->and($verify->result->outcome)->toBe('passed');
});

test('Cloud rename approvals show the node as read and reject stale changes', function (array $selector, array $change): void {
    $office = $this->app->make(Office::class);
    $read = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'drive-1',
        'selector' => (object) $selector,
    ]));
    $rename = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'drive-1',
        'command' => RenameCloudNode::COMMAND,
        'read_token' => $read->result->read_token,
        'arguments' => (object) ['node_id' => 'file-1', 'new_name' => 'MSA-2026.pdf'],
    ]));
    expect($rename->ok)->toBeTrue();
    $plan = $rename->result;
    $stored = $this->app->make(Proposals::class)->find($this->ctx, 'drive-1', $plan->proposal_id);
    $expected = [
        'node_id' => 'file-1',
        'previous_name' => 'MSA.pdf',
        'node_kind' => 'file',
        'parent_id' => 'dir-contracts',
        'parent_name' => 'Contracts',
        'new_name' => 'MSA-2026.pdf',
    ];
    expect($stored->plan->base->toArray())->toBe(['generation' => 7, 'position' => 12])
        ->and($stored->plan->preconditions)->toMatchArray($expected)
        ->and($plan->summary)->toContain('Contracts', 'MSA.pdf', 'MSA-2026.pdf');

    $this->host->generation += $change['generation'] ?? 0;
    $this->host->position += $change['position'] ?? 0;
    $this->host->nodes['file-1'] = ($change['node'] ?? []) + $this->host->nodes['file-1'];
    $workspace = $this->app->make(OfficeWorkspaceService::class);
    expect($workspace->showProposal($this->ctx, $plan->proposal_id)['diff'])->toMatchArray(['kind' => 'cloud_rename_node'] + $expected);
    $decision = $workspace->decideProposal($this->ctx, $plan->proposal_id, $plan->digest, true);
    if ($change === []) {
        expect($decision['proposal']['execution']['owner_status'])->toBe('committed')
            ->and($this->host->commits)->toBe(1);

        return;
    }

    expect($decision['proposal']['execution'])->toMatchArray(['owner_status' => 'rejected', 'rejection_reason' => 'precondition_failed'])
        ->and($this->host->commits)->toBe(0);
})->with([
    'tree' => [['kind' => 'cloud_folder_tree', 'depth' => 2]],
    'meta' => [['kind' => 'cloud_node_meta', 'node_id' => 'file-1']],
])->with([
    'unchanged' => [[]],
    'new generation' => [['generation' => 1]],
    'new position' => [['position' => 1]],
    'renamed' => [['node' => ['name' => 'Changed.pdf']]],
    'moved' => [['node' => ['parent_id' => 'elsewhere']]],
    'different kind' => [['node' => ['kind' => 'folder']]],
]);

test('Cloud tree proposals require a named target of the right kind', function (string $command, array $arguments): void {
    $this->host->nodes['blank'] = ['node_id' => 'blank', 'parent_id' => 'root-1', 'name' => '  ', 'kind' => 'file'];
    $office = $this->app->make(Office::class);
    $read = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => 'drive-1',
        'selector' => (object) ['kind' => 'cloud_folder_tree', 'depth' => 2],
    ]));
    $prepare = $office->handle($this->ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'drive-1',
        'command' => $command,
        'read_token' => $read->result->read_token,
        'arguments' => (object) $arguments,
    ]));
    expect($prepare->errorCode)->toBe(ErrorCode::PreconditionFailed);
})->with([
    'file as parent' => [CreateCloudFolder::COMMAND, ['parent_id' => 'file-1', 'name' => 'Archive']],
    'blank name' => [RenameCloudNode::COMMAND, ['node_id' => 'blank', 'new_name' => 'Archive']],
    'unnamed root as parent' => [CreateCloudFolder::COMMAND, ['parent_id' => 'root-1', 'name' => 'Archive']],
    'rename unnamed root' => [RenameCloudNode::COMMAND, ['node_id' => 'root-1', 'new_name' => 'Archive']],
]);

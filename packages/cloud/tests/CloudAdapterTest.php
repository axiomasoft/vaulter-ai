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

test('Cloud adapter handles Octane flush, reads folder tree and node meta, blocks path traversal, and commits after human approval', function (): void {
    $source = new class implements CloudSource
    {
        public function readFolderTree(CallContext $context, ResourceEntry $resource, ?string $folderId, int $depth, ?int $limit, ?string $cursor): array
        {
            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'root_folder_id' => $folderId ?? 'root-1',
                'generation' => 1,
                'position' => 1,
                'nodes' => [
                    ['node_id' => 'dir-contracts', 'parent_id' => 'root-1', 'name' => 'Contracts', 'kind' => 'folder', 'mime_type' => null, 'size_bytes' => 0],
                    ['node_id' => 'file-1', 'parent_id' => 'dir-contracts', 'name' => 'MSA.pdf', 'kind' => 'file', 'mime_type' => 'application/pdf', 'size_bytes' => 42000],
                ],
            ];
        }

        public function readNodeMeta(CallContext $context, ResourceEntry $resource, string $nodeId): ?array
        {
            if ($nodeId !== 'file-1') {
                return null;
            }

            return [
                'resource_id' => $resource->resourceId,
                'tenant_id' => $context->tenantId,
                'subject' => $context->effectiveSubject,
                'node_id' => 'file-1',
                'parent_id' => 'dir-contracts',
                'name' => 'MSA.pdf',
                'node_kind' => 'file',
                'mime_type' => 'application/pdf',
                'size_bytes' => 42000,
                'updated_at' => '2026-12-20T10:00:00Z',
                'generation' => 1,
                'position' => 1,
            ];
        }

        public function searchCitations(CallContext $context, ResourceEntry $resource, string $query): array
        {
            return [
                ['node_id' => 'file-1', 'path' => '/Contracts/MSA.pdf', 'snippet' => 'MSA.pdf'],
            ];
        }
    };

    $executor = new class implements CloudCommandExecutor
    {
        public int $commits = 0;

        /** @var array<string, CommandOutcome> */
        private array $outcomes = [];

        public function commit(CommandScope $scope, PreparedPlan $plan): CommandOutcome
        {
            $this->commits++;
            $outcome = new CommandOutcome($scope->commandId, 'committed', 'rcpt-cloud-'.$this->commits, new Marker(1, 2));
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
                    (object) ['name' => 'cloud_folder_present', 'passed' => true, 'actual' => '2026 Archive'],
                ],
            ];
        }
    };

    $directory = new InMemoryResourceDirectory;
    $directory->put('t1', 'p1', 'user/editor', new ResourceEntry('drive-1', ResourceType::Cloud, 'Team Cloud', 'snapshot'), ['view', 'edit']);

    $this->app->instance(CloudSource::class, $source);
    $this->app->instance(CloudCommandExecutor::class, $executor);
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
    expect($this->app->make(ProposalDiffBuilder::class)->build($stored))->toMatchArray([
        'kind' => 'cloud_create_folder',
        'parent_id' => 'dir-contracts',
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

    // Rename node prepares cleanly.
    $rename = $office->handle($ctx, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
        'resource_id' => 'drive-1',
        'command' => RenameCloudNode::COMMAND,
        'read_token' => $meta->result->read_token,
        'arguments' => (object) ['node_id' => 'file-1', 'new_name' => 'MSA-2026.pdf'],
    ]));
    expect($rename->ok)->toBeTrue();
});

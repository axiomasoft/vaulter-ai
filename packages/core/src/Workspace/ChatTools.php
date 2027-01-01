<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use DateTimeImmutable;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ListsAdditionalReadSelectors;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\Prepare;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Persistence\SystemClock;
use Vaulter\Ai\Core\Persistence\ToolCallLedger;
use Vaulter\Ai\Core\Protocol\ModelToolArguments;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Schema\EditorContextSchema;

final readonly class ChatTools
{
    public function __construct(
        private OfficeDatabase $db,
        private Runs $runs,
        private ChatWorkspace $chat,
        private ToolCallLedger $ledger,
        private ResourceDirectory $resources,
        private HostPolicy $policy,
        private OfficeRegistry $registry,
        private WireValidator $validator,
        private Office $office,
        private Proposals $proposals,
        private OwnerRoutes $routes,
        private StepCommitCoordinator $commits,
        private Prepare $prepare,
        private WireErrorMapper $errors,
        private ?CommandWriteCapability $writeCapability = null,
        private ?RunAuthority $authority = null,
        private Clock $clock = new SystemClock,
    ) {}

    /** @param list<string> $scope
     * @return array<string,array<string,mixed>>
     */
    public function catalog(CallContext $context, array $scope): array
    {
        $mandate = $this->authority?->current($context);
        if ($mandate !== null) {
            $scope = array_values(array_intersect($scope, $mandate->resources()));
        }
        if ($scope === []) {
            return [];
        }
        $readable = $this->resources->filterAccessible($context, $scope);
        $targets = array_values(array_filter($scope, static fn (string $id): bool => isset($readable[$id])));
        if ($targets === []) {
            return [];
        }
        $commands = [];
        $commandMetadata = [];
        $commandNames = [];
        $protection = ContentProtectionPolicy::resolve($context, null);
        foreach ($readable as $entry) {
            $descriptors = $this->allowedDescriptors($context, $entry);
            if ($descriptors !== []) {
                $commands[$entry->resourceId] = [];
                $commandMetadata[$entry->resourceId] = [];
                foreach ($descriptors as $descriptor) {
                    $commands[$entry->resourceId][$descriptor->command] = $descriptor->inputSchema;
                    $commandNames[$descriptor->command] = $descriptor->command;
                    $commandMetadata[$entry->resourceId][$descriptor->command] = [
                        'command' => $descriptor->command,
                        'name' => $descriptor->name,
                        'version' => $descriptor->version,
                        'effect' => $descriptor->effect,
                        'required_permission' => $descriptor->requiredPermission,
                    ];
                }
            }
        }

        $commandSchema = $commandNames !== []
            ? $this->validator->forDiscovery([], array_values($commandNames))
            : $this->validator;
        $readFeatures = $this->readFeaturesFor($context, array_values($readable));
        $readValidator = $readFeatures !== []
            ? $this->validator->withFeatures($readFeatures)
            : $this->validator;
        $tools = [];
        foreach ([OfficeOperation::Read, OfficeOperation::Describe, OfficeOperation::Prepare,
            OfficeOperation::Commit, OfficeOperation::Status, OfficeOperation::Verify] as $operation) {
            if ($mandate !== null && ! $mandate->permits($operation)) {
                continue;
            }
            $needsCommand = in_array($operation, [OfficeOperation::Describe, OfficeOperation::Prepare, OfficeOperation::Commit], true);
            if ($needsCommand && $commands === []) {
                continue;
            }
            $validator = match (true) {
                in_array($operation, [OfficeOperation::Describe, OfficeOperation::Prepare], true) => $commandSchema,
                $operation === OfficeOperation::Read => $readValidator,
                default => $this->validator,
            };
            $tools[$operation->toolName()] = [
                'version' => '1',
                'input_schema' => $validator->toolInputSchema($operation),
                'resource_ids' => $needsCommand ? array_values(array_intersect($targets, array_keys($commands))) : $targets,
                'commands' => $needsCommand ? $commands : [],
                'command_metadata' => $needsCommand ? $commandMetadata : [],
                'content_protection' => $protection->describe(),
                'editor_context_contract' => [
                    'version' => EditorContextSchema::VERSION,
                    'schema_version' => EditorContextSchema::SCHEMA_VERSION,
                ],
            ];
        }

        return $tools;
    }

    /**
     * @param  list<string>  $scope
     */
    public function catalogVersion(CallContext $context, array $scope): string
    {
        $profile = $this->policy->profile($context);
        $catalog = $this->catalog($context, $scope);
        ksort($catalog, SORT_STRING);

        return hash('sha256', json_encode([
            'subject' => $context->effectiveSubject,
            'policy_revision' => $profile->revision,
            'scope' => $scope,
            'tools' => array_keys($catalog),
            'commands' => array_map(
                static fn (array $tool): array => array_map(static fn (mixed $items): array => is_array($items) ? array_keys($items) : [], is_array($tool['commands'] ?? null) ? $tool['commands'] : []),
                $catalog,
            ),
        ], JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $scope */
    public function request(
        CallContext $context, string $sessionId, string $runId, string $runLease,
        int $ordinal, string $tool, string $json, array $scope,
    ): void {
        $operation = OfficeOperation::fromToolName($tool) ?? throw OfficeException::invalidInput();
        $profile = $this->policy->profile($context);
        $readable = array_values($this->resources->filterAccessible($context, $scope));
        $features = array_values(array_unique([
            ...$this->readFeaturesFor($context, $readable),
            ...$profile->additionalReadSelectors,
            ...$profile->commands,
        ]));
        $json = ModelToolArguments::decode($operation, $profile->modelToolSchema, $json, $this->validator, $features);
        $request = $this->ledger->parse($operation, $json);
        $this->authority?->current($context, $runId)?->check($request);
        $this->authorize($context, $request, $scope);

        $this->db->transaction(function () use ($context, $sessionId, $runId, $runLease, $ordinal, $operation, $json, $scope): void {
            $call = $this->ledger->request($context, $runId, $runLease, $ordinal, $operation, $json);
            if ($call['created']) {
                $this->chat->append($context, $sessionId, $runId, 'tool.requested', [
                    'call_id' => $call['id'], 'tool' => $operation->toolName(),
                ], $scope);
            }
        }, $context->tenantId);
    }

    /**
     * @param  array{id:string, step_id:int, state:string}  $call
     * @param  list<string>  $scope
     * @return array{state:string, message:array<string,mixed>}
     */
    public function deliver(CallContext $context, string $sessionId, string $runId, string $runLease, array $call, array $scope): array
    {
        $step = $this->runs->findStep($context, $runId, $call['step_id']) ?? throw OfficeException::resourceUnavailable();
        $json = $step->resumeInput['tool_input'] ?? null;
        $request = $this->ledger->parse($step->operation, is_string($json) ? $json : '');
        $this->authorize($context, $request, $scope);
        $this->authority?->current($context, $runId)?->check($request);
        $message = [
            'role' => 'tool',
            'name' => $step->operation->toolName(),
            'call_id' => $call['id'],
            'arguments' => $request->input,
        ];
        if (! in_array($call['state'], ['requested', 'awaiting_approval', 'dispatched'], true)) {
            return ['state' => $call['state'], 'message' => $message + ['response' => $step->compactResult]];
        }

        if ($call['state'] === 'requested' && $this->runs->remainingSeconds($context, $runId) === 0) {
            throw OfficeException::limitExceeded('max_run_seconds');
        }
        $lease = $this->ledger->claim($context, $runId, $runLease, $call['id']);
        if ($lease === null) {
            return ['state' => 'dispatched', 'message' => $message];
        }
        if ($step->operation !== OfficeOperation::Commit) {
            // Owner reads must run outside our transaction. Settle Prepare's write with the ledger.
            $storePrepared = null;
            try {
                if ($step->operation === OfficeOperation::Prepare) {
                    $storePrepared = $this->prepare->stage($context, $request);
                    $response = null;
                } else {
                    $response = $this->office->handle($context, $request);
                }
            } catch (OfficeException $e) {
                $response = $this->errors->toResponse($step->operation, $e->errorCode, 1);
            }

            return $this->db->transaction(function () use ($context, $sessionId, $runId, $runLease, $call, $scope, $step, $lease, $response, $storePrepared, $message): array {
                $this->ledger->lockRun($context, $runId, $runLease);
                $response = $storePrepared !== null ? $storePrepared() : $response;
                assert($response instanceof OfficeResponse);
                $proposal = $this->stringField($response, 'proposal_id');
                $receipt = $this->stringField($response, 'receipt_id');
                $state = $response->ok ? 'verified' : 'failed';
                $this->ledger->transition($context, $runId, $runLease, $call['id'], $lease, $state, $proposal,
                    $this->stringField($response, 'command_id'), $receipt);
                $this->runs->updateStep($context, $runId, $step->stepId, $response->ok ? 'finished' : 'failed',
                    receiptId: $receipt, compactResult: $response->toArray(), safeError: $response->errorCode?->value);
                if ($proposal !== null && ($response->result->approval ?? null) === 'human') {
                    $this->chat->append($context, $sessionId, $runId, 'approval.required', ['call_id' => $call['id'], 'proposal_id' => $proposal], $scope);
                }
                if ($step->operation === OfficeOperation::Verify && $receipt !== null && $response->ok) {
                    $this->chat->append($context, $sessionId, $runId, 'tool.verified', [
                        'call_id' => $call['id'],
                        'receipt_id' => $receipt,
                        'verification' => $response->toArray(),
                    ], $scope);
                }

                return ['state' => $state, 'message' => $message + ['response' => $response->toArray()]];
            }, $context->tenantId);
        }

        $resource = $request->input->resource_id;
        $proposalId = $request->input->proposal_id;
        $digest = $request->input->digest;
        if (! is_string($resource) || ! is_string($proposalId) || ! is_string($digest)) {
            throw OfficeException::invalidInput();
        }
        $proposal = $this->proposals->find($context, $resource, $proposalId) ?? throw OfficeException::resourceUnavailable();
        $boundRoute = $this->routes->forProposal($context, $proposalId);
        $command = $boundRoute->commandId
            ?? 'cmd-chat-'.hash('sha256', 'command:'.$call['id']);
        $this->db->transaction(
            fn () => $this->ledger->transition($context, $runId, $runLease, $call['id'], $lease, 'dispatched', $proposalId, $command, release: false),
            $context->tenantId,
        );
        $response = $this->commits->executeStandaloneCommit($context, $resource, $proposalId, $digest, $command);
        if ($boundRoute === null && $response->errorCode === ErrorCode::IdempotencyConflict) {
            $concurrentRoute = $this->routes->forProposal($context, $proposalId);
            if ($concurrentRoute !== null && $concurrentRoute->commandId !== $command) {
                $command = $concurrentRoute->commandId;
                $this->db->transaction(
                    fn () => $this->ledger->transition($context, $runId, $runLease, $call['id'], $lease, 'dispatched', $proposalId, $command, release: false),
                    $context->tenantId,
                );
                $response = $this->commits->executeStandaloneCommit($context, $resource, $proposalId, $digest, $command);
            }
        }
        // A pending proposal still reports ApprovalRequired after its decision deadline.
        if ($response->errorCode === ErrorCode::ApprovalRequired && new DateTimeImmutable($proposal->plan->expiresAt) <= $this->db->clockNow($this->clock)) {
            $response = $this->errors->toResponse(OfficeOperation::Commit, ErrorCode::ProposalExpired);
        }
        $receipt = $this->stringField($response, 'receipt_id');
        $verification = $receipt === null ? null : $this->office->handle($context, new OfficeRequest(1, OfficeOperation::Verify, (object) [
            'resource_id' => $resource, 'receipt_id' => $receipt, 'mode' => 'at_commit',
        ]));
        $result = $response->toArray();
        if ($verification !== null) {
            $result['verification'] = $verification->toArray();
        }
        $state = match (true) {
            $verification?->ok === true && ($verification->result->outcome ?? null) === 'passed' => 'verified',
            $verification?->retryable === true,
            $response->retryable === true,
            ($response->result->state ?? null) === 'running' => 'dispatched',
            $receipt !== null => 'committed',
            $response->errorCode === ErrorCode::ApprovalRequired => 'awaiting_approval',
            default => 'rejected',
        };
        if ($state === 'awaiting_approval') {
            $result['status'] = 403;
        }
        $this->db->transaction(function () use ($context, $sessionId, $runId, $runLease, $call, $lease, $scope, $step, $state, $proposal, $command, $receipt, $result, $response): void {
            $proposalId = $proposal->plan->proposalId;
            $this->ledger->transition($context, $runId, $runLease, $call['id'], $lease, $state, $proposalId,
                $state === 'awaiting_approval' ? null : $command, $receipt);
            $this->runs->updateStep($context, $runId, $step->stepId, match ($state) {
                'verified' => 'verified',
                'committed' => 'failed',
                'awaiting_approval' => 'waiting',
                'dispatched' => 'dispatched',
                default => 'failed',
            }, receiptId: $receipt, compactResult: $result,
                safeError: $response->errorCode->value ?? ($state === 'committed' ? 'verification_failed' : null),
                clearSafeError: true);
            $details = ['call_id' => $call['id'], 'proposal_id' => $proposalId];
            if ($state === 'awaiting_approval' && $step->safeError !== ErrorCode::ApprovalRequired->value) {
                $this->chat->append($context, $sessionId, $runId, 'approval.required', $details + ['status' => 403], $scope);
            }
            if ($receipt !== null && $state !== 'dispatched') {
                $details += ['command_id' => $command, 'receipt_id' => $receipt];
                $this->chat->append($context, $sessionId, $runId, 'tool.committed', $details, $scope);
                if ($state === 'verified') {
                    $this->chat->append($context, $sessionId, $runId, 'tool.verified', $details + ['verification' => $result['verification']], $scope);
                }
            }
        }, $context->tenantId);

        return ['state' => $state, 'message' => $message + ['response' => $result]];
    }

    /** @param list<string> $scope */
    private function authorize(CallContext $context, OfficeRequest $request, array $scope): void
    {
        $resource = $request->input->resource_id ?? null;
        if ($request->operation === OfficeOperation::Search || ! is_string($resource) || ! in_array($resource, $scope, true)) {
            throw OfficeException::resourceUnavailable();
        }
        $entry = $this->resources->findAccessible($context, $resource) ?? throw OfficeException::resourceUnavailable();
        if (! in_array($request->operation, [OfficeOperation::Describe, OfficeOperation::Prepare, OfficeOperation::Commit], true)) {
            return;
        }
        $commands = $this->commands($context, $entry);
        $command = $request->input->command ?? null;
        if ($commands === [] || (is_string($command) && ! isset($commands[$command]))) {
            throw OfficeException::resourceUnavailable();
        }
        $arguments = $request->input->arguments ?? null;
        if (is_string($command) && $arguments instanceof stdClass && ! $this->validator->isValidToolArguments($arguments, $commands[$command])) {
            throw OfficeException::invalidInput();
        }
    }

    /** @return array<string,stdClass> */
    private function commands(CallContext $context, ResourceEntry $entry): array
    {
        $commands = [];
        foreach ($this->allowedDescriptors($context, $entry) as $descriptor) {
            $commands[$descriptor->command] = $descriptor->inputSchema;
        }

        return $commands;
    }

    /** @return list<CommandDescriptor> */
    private function allowedDescriptors(CallContext $context, ResourceEntry $entry): array
    {
        $allowed = [];
        $commands = $this->authority?->current($context)?->commands($entry->resourceId);
        foreach ($this->registry->allowedDescriptors($context, $this->policy, $entry, $this->writeCapability) as $descriptor) {
            if (($commands === null || in_array($descriptor->command, $commands, true))
                && $this->resources->findAccessible($context, $entry->resourceId, $descriptor->requiredPermission) !== null) {
                $allowed[] = $descriptor;
            }
        }

        return $allowed;
    }

    /**
     * @param  list<ResourceEntry>  $entries
     * @return list<string>
     */
    private function readFeaturesFor(CallContext $context, array $entries): array
    {
        $profile = $this->policy->profile($context);
        $features = [];
        foreach ($entries as $entry) {
            $reader = $this->registry->reader($entry->resourceType);
            if ($reader === null) {
                continue;
            }
            if ($reader instanceof ListsReadSelectors) {
                foreach ($reader->baseSelectors($context, $entry) as $selector) {
                    $features[] = $selector;
                }
            }
            if ($reader instanceof ListsAdditionalReadSelectors) {
                foreach ($reader->additionalSelectors($context, $entry) as $selector) {
                    if (in_array($selector, $profile->additionalReadSelectors, true)) {
                        $features[] = $selector;
                    }
                }
            }
        }

        return array_values(array_unique($features));
    }

    private function stringField(OfficeResponse $response, string $field): ?string
    {
        $value = $response->result->{$field} ?? null;

        return is_string($value) ? $value : null;
    }
}

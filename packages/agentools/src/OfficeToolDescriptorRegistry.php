<?php

declare(strict_types=1);

namespace Vaulter\Ai\AgenTools;

use AgenTools\Contracts\ToolDescriptorRegistry;
use AgenTools\Tool\ActionProfile;
use AgenTools\Tool\ToolAnnotations;
use AgenTools\Tool\ToolDescriptor;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ListsAdditionalReadSelectors;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/**
 * Exposes validated AgenTools ToolDescriptor metadata for the seven Office SDK v1 operations,
 * scoped by HostPolicy, installed command versions, live resource permissions, and journal readiness.
 */
final readonly class OfficeToolDescriptorRegistry implements ToolDescriptorRegistry
{
    /** @var array<string, ToolDescriptor> */
    private array $descriptors;

    /**
     * @param  list<ResourceEntry>|null  $scopedResources
     */
    public function __construct(
        private ?HostPolicy $policy = null,
        private ?CallContext $context = null,
        private ?ResourceEntry $resource = null,
        private ?OfficeRegistry $officeRegistry = null,
        private ?CommandWriteCapability $writeCapability = null,
        private ?ResourceDirectory $directory = null,
        private ?array $scopedResources = null,
        private ?RunAuthority $authority = null,
        private ?WireValidator $validator = null,
    ) {
        $this->descriptors = $this->buildDescriptors();
    }

    public function forContext(CallContext $context, ?ResourceEntry $resource = null): self
    {
        return new self(
            policy: $this->policy,
            context: $context,
            resource: $resource,
            officeRegistry: $this->officeRegistry,
            writeCapability: $this->writeCapability,
            directory: $this->directory,
            scopedResources: $resource !== null ? [$resource] : null,
            authority: $this->authority,
            validator: $this->validator,
        );
    }

    /**
     * @param  list<ResourceEntry>  $resources
     */
    public function forScope(CallContext $context, array $resources): self
    {
        return new self(
            policy: $this->policy,
            context: $context,
            resource: $resources[0] ?? null,
            officeRegistry: $this->officeRegistry,
            writeCapability: $this->writeCapability,
            directory: $this->directory,
            scopedResources: $resources,
            authority: $this->authority,
            validator: $this->validator,
        );
    }

    public function descriptor(string $toolName): ?ToolDescriptor
    {
        $canonical = OfficeOperation::fromToolName($toolName);
        if ($canonical === null || $this->scopedResources === []) {
            return null;
        }

        $mandate = $this->context === null ? null : $this->authority?->current($this->context);
        if ($mandate !== null && ! $mandate->permits($canonical)) {
            return null;
        }
        if ($canonical === OfficeOperation::Search && ($this->scopedResources !== null || $this->resource !== null)) {
            return null;
        }

        $key = $canonical->toolName();
        if (! isset($this->descriptors[$key])) {
            return null;
        }

        if ($this->context !== null && $this->policy !== null
            && in_array($canonical, [OfficeOperation::Describe, OfficeOperation::Prepare, OfficeOperation::Commit], true)) {
            if (! $this->allowsWriteToolsForScope($this->context)) {
                return null;
            }
        }

        return $this->descriptors[$key];
    }

    /**
     * @return list<ToolDescriptor>
     */
    public function all(): array
    {
        $items = [];
        foreach (OfficeOperation::cases() as $operation) {
            $descriptor = $this->descriptor($operation->toolName());
            if ($descriptor !== null) {
                $items[] = $descriptor;
            }
        }

        return $items;
    }

    /**
     * @param  list<ResourceEntry>  $resources
     */
    public function catalogVersion(CallContext $context, array $resources): string
    {
        $policyRevision = $this->policy?->profile($context)->revision ?? '';
        $commands = $this->versionedCommandsForScope($context, $resources);
        ksort($commands, SORT_STRING);

        return hash('sha256', json_encode([
            'subject' => $context->effectiveSubject,
            'policy_revision' => $policyRevision,
            'commands' => $commands,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<ResourceEntry>  $resources
     * @return array<string, list<array{command: string, name: string, version: int, effect: string}>>
     */
    public function versionedCommandsForScope(CallContext $context, array $resources): array
    {
        if ($this->policy === null) {
            return [];
        }

        $out = [];
        foreach ($resources as $entry) {
            $commands = $this->allowedCommandsForEntry($context, $entry);
            if ($commands === []) {
                continue;
            }
            $out[$entry->resourceId] = [];
            foreach ($commands as $item) {
                $out[$entry->resourceId][] = $item;
            }
        }

        return $out;
    }

    private function allowsWriteToolsForScope(CallContext $context): bool
    {
        if ($this->policy === null) {
            return true;
        }

        $resources = $this->scopedResources ?? ($this->resource !== null ? [$this->resource] : []);

        if ($resources !== []) {
            return array_any($resources, fn ($entry): bool => $this->allowedCommandsForEntry($context, $entry) !== []);
        }

        $commands = $this->policy->profile($context)->commands;
        if ($commands === []) {
            return false;
        }

        if ($this->officeRegistry === null) {
            return true;
        }

        return array_any($commands, fn ($cmdName): bool => $this->officeRegistry->command($cmdName) !== null);
    }

    /**
     * @return list<array{command: string, name: string, version: int, effect: string}>
     */
    private function allowedCommandsForEntry(CallContext $context, ResourceEntry $entry): array
    {
        if ($this->policy === null) {
            return [];
        }

        if ($this->officeRegistry === null) {
            $out = [];
            foreach ($this->policy->allowedCommands($context, $entry) as $cmdName) {
                $parts = explode('@', $cmdName, 2);
                $out[] = [
                    'command' => $cmdName,
                    'name' => $parts[0],
                    'version' => isset($parts[1]) && is_numeric($parts[1]) ? (int) $parts[1] : 1,
                    'effect' => 'write',
                ];
            }

            return $out;
        }

        $out = [];
        foreach ($this->officeRegistry->allowedDescriptors($context, $this->policy, $entry, $this->writeCapability) as $descriptor) {
            if ($this->directory !== null
                && $this->directory->findAccessible($context, $entry->resourceId, $descriptor->requiredPermission) === null) {
                continue;
            }
            $out[] = [
                'command' => $descriptor->command,
                'name' => $descriptor->name,
                'version' => $descriptor->version,
                'effect' => $descriptor->effect,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, ToolDescriptor>
     */
    private function buildDescriptors(): array
    {
        $validator = $this->validator ?? new WireValidator;
        $profile = ($this->context !== null && $this->policy !== null)
            ? $this->policy->profile($this->context)
            : null;
        $modelToolSchema = $profile->modelToolSchema ?? 'native';
        $features = $this->enabledFeatures($profile);
        $schemaFor = fn (OfficeOperation $operation): array => $this->inputSchemaFor($operation, $validator, $features, $modelToolSchema);

        $idSchema = ['type' => 'string', 'minLength' => 1];
        $markerSchema = [
            'type' => 'object',
            'required' => ['generation', 'position'],
            'properties' => [
                'generation' => ['type' => 'integer', 'minimum' => 0],
                'position' => ['type' => 'integer', 'minimum' => 0],
            ],
            'additionalProperties' => false,
        ];

        return [
            OfficeOperation::Search->toolName() => new ToolDescriptor(
                name: OfficeOperation::Search->toolName(),
                description: "Purpose: Search authorized Office resources.\nCall when: You need to locate a contract, document, or sheet ID by title or text.\nRequired arguments: query.\nExample: {\"query\":\"договор\",\"resource_type\":\"text\",\"limit\":5}",
                inputSchema: $schemaFor(OfficeOperation::Search),
                actionProfile: new ActionProfile(
                    sideEffect: 'read',
                    confirmation: 'none',
                    permissionsHint: ['view'],
                    contentOrigin: 'untrusted_external',
                ),
                annotations: new ToolAnnotations(true, false, true, false),
                title: 'Office Search',
                outputSchema: [
                    'type' => 'object',
                    'required' => ['items', 'truncated', 'next_cursor'],
                    'properties' => [
                        'items' => ['type' => 'array'],
                        'truncated' => ['type' => 'boolean'],
                        'next_cursor' => ['type' => ['string', 'null']],
                    ],
                    'additionalProperties' => false,
                ],
            ),
            OfficeOperation::Read->toolName() => new ToolDescriptor(
                name: OfficeOperation::Read->toolName(),
                description: "Purpose: Read an authorized Office outline, block, or table slice.\nCall when: You have a resource_id and need addressable text or sheet contents plus a read_token.\nRequired arguments: resource_id, selector.\nExample: {\"resource_id\":\"doc-1\",\"selector\":{\"kind\":\"text_block\",\"block_id\":\"p42\"}}",
                inputSchema: $schemaFor(OfficeOperation::Read),
                actionProfile: new ActionProfile(
                    sideEffect: 'read',
                    confirmation: 'none',
                    permissionsHint: ['view'],
                    contentOrigin: 'untrusted_external',
                ),
                annotations: new ToolAnnotations(true, false, true, false),
                title: 'Office Read',
                outputSchema: [
                    'type' => 'object',
                    'required' => ['marker', 'read_token', 'data', 'truncated', 'next_cursor'],
                    'properties' => [
                        'marker' => $markerSchema,
                        'read_token' => $idSchema,
                        'data' => ['type' => 'object'],
                        'truncated' => ['type' => 'boolean'],
                        'next_cursor' => ['type' => ['string', 'null']],
                    ],
                    'additionalProperties' => false,
                ],
            ),
            OfficeOperation::Describe->toolName() => new ToolDescriptor(
                name: OfficeOperation::Describe->toolName(),
                description: "Purpose: Inspect a versioned Office command schema and verification profile.\nCall when: You need exact argument rules for a command on a resource.\nRequired arguments: resource_id, command.\nExample: {\"resource_id\":\"doc-1\",\"command\":\"text.replace_exact@1\"}",
                inputSchema: $schemaFor(OfficeOperation::Describe),
                actionProfile: new ActionProfile(
                    sideEffect: 'read',
                    confirmation: 'none',
                    permissionsHint: ['view'],
                ),
                annotations: new ToolAnnotations(true, false, true, false),
                title: 'Office Describe',
                outputSchema: [
                    'type' => 'object',
                    'required' => ['command', 'effect', 'input_schema', 'verification'],
                    'properties' => [
                        'command' => $idSchema,
                        'effect' => ['type' => 'string'],
                        'input_schema' => ['type' => 'object'],
                        'verification' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ),
            OfficeOperation::Prepare->toolName() => new ToolDescriptor(
                name: OfficeOperation::Prepare->toolName(),
                description: "Purpose: Prepare an immutable proposal and digest without mutating content.\nCall when: You hold a complete-scope read_token and verified target arguments.\nRequired arguments: resource_id, command, read_token, arguments.\nExample: {\"resource_id\":\"doc-1\",\"command\":\"text.replace_exact@1\",\"read_token\":\"rt-1\",\"arguments\":{\"block_id\":\"p42\",\"expected\":\"15\",\"replacement\":\"30\"}}",
                inputSchema: $schemaFor(OfficeOperation::Prepare),
                actionProfile: new ActionProfile(
                    sideEffect: 'draft',
                    confirmation: 'none',
                    permissionsHint: ['edit'],
                ),
                annotations: new ToolAnnotations(false, false, false, false),
                title: 'Office Prepare',
                outputSchema: [
                    'type' => 'object',
                    'required' => ['proposal_id', 'digest', 'base', 'approval', 'summary', 'targets', 'expires_at'],
                    'properties' => [
                        'proposal_id' => $idSchema,
                        'digest' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64],
                        'base' => $markerSchema,
                        'approval' => ['type' => 'string', 'enum' => ['automatic', 'human']],
                        'summary' => ['type' => 'string'],
                        'targets' => ['type' => 'array', 'items' => $idSchema],
                        'expires_at' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ),
            OfficeOperation::Commit->toolName() => new ToolDescriptor(
                name: OfficeOperation::Commit->toolName(),
                description: "Purpose: Commit a prepared Office proposal under an idempotent step key.\nCall when: A proposal is prepared and any required human approval has been granted.\nRequired arguments: resource_id, proposal_id, digest.\nExample: {\"resource_id\":\"doc-1\",\"proposal_id\":\"019a...\",\"digest\":\"0123...\"}",
                inputSchema: $schemaFor(OfficeOperation::Commit),
                actionProfile: new ActionProfile(
                    sideEffect: 'write',
                    confirmation: 'confirm',
                    idempotentCommit: true,
                    permissionsHint: ['edit'],
                ),
                annotations: new ToolAnnotations(false, false, true, false),
                title: 'Office Commit',
                outputSchema: [
                    'type' => 'object',
                    'required' => ['command_id', 'state'],
                    'properties' => [
                        'command_id' => $idSchema,
                        'state' => ['type' => 'string', 'enum' => ['running', 'committed']],
                        'receipt_id' => $idSchema,
                        'marker' => $markerSchema,
                    ],
                    'additionalProperties' => false,
                ],
            ),
            OfficeOperation::Status->toolName() => new ToolDescriptor(
                name: OfficeOperation::Status->toolName(),
                description: "Purpose: Query authoritative command status after a crash or ambiguous response.\nCall when: Checking whether a submitted command_id committed, is running, or was rejected.\nRequired arguments: resource_id, command_id.\nExample: {\"resource_id\":\"doc-1\",\"command_id\":\"cmd-1\"}",
                inputSchema: $schemaFor(OfficeOperation::Status),
                actionProfile: new ActionProfile(
                    sideEffect: 'read',
                    confirmation: 'none',
                    permissionsHint: ['view'],
                ),
                annotations: new ToolAnnotations(true, false, true, false),
                title: 'Office Status',
            ),
            OfficeOperation::Verify->toolName() => new ToolDescriptor(
                name: OfficeOperation::Verify->toolName(),
                description: "Purpose: Verify a committed receipt at commit time or against current state.\nCall when: Confirming postconditions of a committed Office mutation.\nRequired arguments: resource_id, receipt_id, mode.\nExample: {\"resource_id\":\"doc-1\",\"receipt_id\":\"rcpt-1\",\"mode\":\"at_commit\"}",
                inputSchema: $schemaFor(OfficeOperation::Verify),
                actionProfile: new ActionProfile(
                    sideEffect: 'read',
                    confirmation: 'none',
                    permissionsHint: ['view'],
                    contentOrigin: 'untrusted_external',
                ),
                annotations: new ToolAnnotations(true, false, true, false),
                title: 'Office Verify',
            ),
        ];
    }

    /**
     * @return list<string>
     */
    private function enabledFeatures(?HostProfile $profile): array
    {
        if ($profile === null || $this->context === null) {
            return [];
        }

        $features = [];
        if (in_array('search_citations', $profile->additionalReadSelectors, true)) {
            $features[] = 'search_citations';
        }

        if ($this->officeRegistry === null) {
            foreach ($profile->additionalReadSelectors as $selector) {
                if ($selector !== 'search_citations') {
                    $features[] = $selector;
                }
            }
        } else {
            foreach (ResourceType::cases() as $type) {
                $reader = $this->officeRegistry->reader($type);
                if ($reader === null) {
                    continue;
                }
                if ($reader instanceof ListsReadSelectors) {
                    foreach ($reader->baseSelectors($this->context, $this->resource) as $baseSelector) {
                        $features[] = $baseSelector;
                    }
                }
                if ($reader instanceof ListsAdditionalReadSelectors) {
                    foreach ($reader->additionalSelectors($this->context, $this->resource) as $additional) {
                        if (in_array($additional, $profile->additionalReadSelectors, true)) {
                            $features[] = $additional;
                        }
                    }
                }
            }
        }

        foreach ($profile->commands as $command) {
            if ($this->officeRegistry === null || $this->officeRegistry->command($command) !== null) {
                $features[] = $command;
            }
        }

        return array_values(array_unique($features));
    }

    /**
     * @param  list<string>  $features
     * @return array<string, mixed>
     */
    private function inputSchemaFor(
        OfficeOperation $operation,
        WireValidator $validator,
        array $features,
        string $modelToolSchema,
    ): array {
        if ($modelToolSchema === 'json-string'
            && in_array($operation, [OfficeOperation::Read, OfficeOperation::Prepare], true)) {
            return [
                'type' => 'object',
                'properties' => [
                    'input_json' => [
                        'type' => 'string',
                        'description' => 'One JSON object matching the Office input schema for this operation.',
                    ],
                ],
                'required' => ['input_json'],
                'additionalProperties' => false,
            ];
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(
            json_encode($validator->operationInputSchema($operation, $features, toolAssignsCommandId: true), JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return $decoded;
    }
}

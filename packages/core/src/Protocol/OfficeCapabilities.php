<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Protocol;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\ListsAdditionalReadSelectors;
use Vaulter\Ai\Core\Contracts\ListsReadSelectors;
use Vaulter\Ai\Core\Contracts\ResolvesResourceWriteMode;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Contracts\ResourceReader;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\RunAuthority;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/**
 * Computes Office v1 discovery capabilities for a host profile or an authorized resource.
 */
final readonly class OfficeCapabilities
{
    public function __construct(
        private HostPolicy $policy,
        private OfficeRegistry $registry,
        private ResourceDirectory $directory,
        private ConfigRepository $config,
        private ?CommandWriteCapability $writeCapability = null,
        private ?RunAuthority $authority = null,
    ) {}

    /**
     * @return array{
     *   version: int,
     *   selectors: list<string>,
     *   commands: list<string>,
     *   operations: list<string>,
     *   limits: array{read_max_rows: int, read_max_bytes: int, range_max_cells: ?int}
     * }
     */
    public function forProfile(CallContext $context): array
    {
        $profile = $this->policy->profile($context);
        $mandate = $this->authority?->current($context);
        $selectors = [];
        $commands = [];

        foreach (ResourceType::cases() as $type) {
            $reader = $this->registry->reader($type);
            if ($reader === null) {
                continue;
            }
            foreach ($this->baseSelectors($type, $reader, $context) as $selector) {
                $selectors[] = $selector;
            }
            if ($reader instanceof ListsAdditionalReadSelectors) {
                foreach ($reader->additionalSelectors($context) as $additional) {
                    if (in_array($additional, $profile->additionalReadSelectors, true)) {
                        $selectors[] = $additional;
                    }
                }
            }
        }

        foreach ($profile->commands as $name) {
            if ($mandate !== null && ! in_array($name, $mandate->commands(), true)) {
                continue;
            }
            $command = $this->registry->command($name);
            if ($command !== null && $this->registry->reader($command->descriptor()->resourceType) !== null) {
                $commands[] = $name;
            }
        }

        $selectors = array_values(array_unique($selectors));
        $commands = array_values(array_unique($commands));
        $operations = [OfficeOperation::Search->value];
        if ($selectors !== []) {
            $operations[] = OfficeOperation::Read->value;
        }
        if ($commands !== []) {
            $operations[] = OfficeOperation::Describe->value;
            $operations[] = OfficeOperation::Prepare->value;
            $operations[] = OfficeOperation::Commit->value;
        }
        $operations[] = OfficeOperation::Status->value;
        $operations[] = OfficeOperation::Verify->value;

        if ($mandate !== null) {
            $operations = array_values(array_filter($operations, static fn (string $operation): bool => $mandate->permits(OfficeOperation::from($operation))));
        }

        return [
            'version' => 1,
            'selectors' => $selectors,
            'commands' => $commands,
            'operations' => $operations,
            'limits' => $this->limits($selectors),
        ];
    }

    /**
     * @return array{
     *   version: int,
     *   resource_id: string,
     *   resource_type: string,
     *   write_mode: string,
     *   read_only: bool,
     *   selectors: list<string>,
     *   commands: list<string>,
     *   command_permissions: array<string, string>,
     *   approval?: string,
     *   unavailable_reason?: string,
     *   operations: list<string>,
     *   limits: array{read_max_rows: int, read_max_bytes: int, range_max_cells: ?int}
     * }
     */
    public function forResource(CallContext $context, string $resourceId): array
    {
        $mandate = $this->authority?->current($context);
        if ($mandate !== null && ! in_array($resourceId, $mandate->resources(), true)) {
            throw OfficeException::resourceUnavailable();
        }
        $entry = $this->directory->findAccessible($context, $resourceId, 'view');
        if ($entry === null) {
            throw OfficeException::resourceUnavailable();
        }

        $reader = $this->registry->reader($entry->resourceType);
        if ($reader === null) {
            throw OfficeException::resourceUnavailable();
        }

        $profile = $this->policy->profile($context);
        $selectors = $this->baseSelectors($entry->resourceType, $reader, $context, $entry);
        if ($reader instanceof ListsAdditionalReadSelectors) {
            foreach ($reader->additionalSelectors($context, $entry) as $additional) {
                if (in_array($additional, $profile->additionalReadSelectors, true) && ! in_array($additional, $selectors, true)) {
                    $selectors[] = $additional;
                }
            }
        }

        $rawMode = $entry->writeMode;
        if ($rawMode === null && $this->writeCapability instanceof ResolvesResourceWriteMode) {
            $rawMode = $this->writeCapability->writeMode($context, $entry);
        }
        $commands = [];
        $commandPermissions = [];
        $permCache = ['view' => true];
        $descriptors = $rawMode === 'read_only'
            ? []
            : $this->registry->allowedDescriptors($context, $this->policy, $entry);
        $hasPermission = false;
        foreach ($descriptors as $descriptor) {
            if ($mandate !== null && ! in_array($descriptor->command, $mandate->commands($resourceId), true)) {
                continue;
            }
            $perm = $descriptor->requiredPermission !== '' ? $descriptor->requiredPermission : 'view';
            if (! array_key_exists($perm, $permCache)) {
                $permCache[$perm] = $this->directory->findAccessible($context, $resourceId, $perm) !== null;
            }
            // Some owners check edit rights themselves. Check ACL first to distinguish
            // a denied action from one the installed owner cannot perform.
            if (! $permCache[$perm]) {
                continue;
            }
            $hasPermission = true;
            if ($this->writeCapability !== null && ! $this->writeCapability->canWrite($context, $entry, $descriptor)) {
                continue;
            }
            $commands[] = $descriptor->command;
            $commandPermissions[$descriptor->command] = $perm;
        }
        $commands = array_values(array_unique($commands));
        $readOnly = $commands === [];
        // Never identify a denied command or publish the raw mode of a protected resource.
        $reason = match (true) {
            $rawMode === 'read_only' => 'read_only',
            $descriptors !== [] && ! $hasPermission => 'permission_required',
            default => 'no_supported_commands',
        };
        $writeMode = $readOnly ? 'read_only' : ($rawMode === 'journal' ? 'journal' : 'snapshot');

        $operations = [];
        if ($selectors !== []) {
            $operations[] = OfficeOperation::Read->value;
        }
        if ($commands !== []) {
            $operations[] = OfficeOperation::Describe->value;
            $operations[] = OfficeOperation::Prepare->value;
            $operations[] = OfficeOperation::Commit->value;
        }
        $operations[] = OfficeOperation::Status->value;
        $operations[] = OfficeOperation::Verify->value;

        if ($mandate !== null) {
            $operations = array_values(array_filter($operations, static fn (string $operation): bool => $mandate->permits(OfficeOperation::from($operation))));
        }

        return [
            'version' => 1,
            'resource_id' => $entry->resourceId,
            'resource_type' => $entry->resourceType->value,
            'write_mode' => $writeMode,
            'read_only' => $readOnly,
            ...($readOnly ? ['unavailable_reason' => $reason] : ['approval' => $profile->approval->value]),
            'selectors' => $selectors,
            'commands' => $commands,
            'command_permissions' => $commandPermissions,
            'operations' => $operations,
            'limits' => $this->limits($selectors),
        ];
    }

    /**
     * Compute a deterministic catalog version bound to capabilities, resource mode/type, and policy revision.
     * Caches keyed by this fingerprint never replace execution-time authorization.
     *
     * @param  array<string, mixed>  $capabilities
     */
    public function catalogVersion(array $capabilities, string $policyRevision = ''): string
    {
        $selectors = is_array($capabilities['selectors'] ?? null) ? array_values(array_unique(array_filter($capabilities['selectors'], is_string(...)))) : [];
        $commands = is_array($capabilities['commands'] ?? null) ? array_values(array_unique(array_filter($capabilities['commands'], is_string(...)))) : [];
        $operations = is_array($capabilities['operations'] ?? null) ? array_values(array_unique(array_filter($capabilities['operations'], is_string(...)))) : [];
        sort($selectors, SORT_STRING);
        sort($commands, SORT_STRING);
        sort($operations, SORT_STRING);

        return hash('sha256', json_encode([
            'version' => $capabilities['version'] ?? 1,
            'resource_type' => $capabilities['resource_type'] ?? null,
            'write_mode' => $capabilities['write_mode'] ?? null,
            'policy_revision' => $policyRevision,
            'selectors' => $selectors,
            'commands' => $commands,
            'operations' => $operations,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    private function baseSelectors(
        ResourceType $type,
        ResourceReader $reader,
        CallContext $context,
        ?ResourceEntry $resource = null,
    ): array {
        if ($reader instanceof ListsReadSelectors) {
            return $reader->baseSelectors($context, $resource);
        }

        return match ($type) {
            ResourceType::Text => ['text_outline', 'text_block'],
            ResourceType::Sheet => ['sheet_catalog', 'sheet_table'],
            default => [],
        };
    }

    /**
     * @param  list<string>  $selectors
     * @return array{read_max_rows: int, read_max_bytes: int, range_max_cells: ?int}
     */
    private function limits(array $selectors): array
    {
        $maxRows = $this->config->get('vaulter-ai.limits.read_max_rows', 20);
        $maxBytes = $this->config->get('vaulter-ai.limits.read_max_bytes', 16384);
        $rangeMax = $this->config->get('vaulter-ai-sheets.range_read.max_cells', 100);

        return [
            'read_max_rows' => is_int($maxRows) && $maxRows > 0 ? $maxRows : 20,
            'read_max_bytes' => is_int($maxBytes) && $maxBytes > 0 ? $maxBytes : 16384,
            'range_max_cells' => in_array('sheet_range', $selectors, true)
                ? (is_int($rangeMax) && $rangeMax > 0 ? $rangeMax : 100)
                : null,
        ];
    }
}

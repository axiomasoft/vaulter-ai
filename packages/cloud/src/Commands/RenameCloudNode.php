<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Ai\Cloud\Writing\CloudCommandOwner;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\OfficeCommand;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/**
 * Human-gated command renaming an authorized Cloud folder or file (`cloud.rename_node@1`).
 */
final readonly class RenameCloudNode implements OfficeCommand
{
    public const string COMMAND = 'cloud.rename_node@1';

    public function __construct(
        private OfficeRegistry $registry,
        private HostPolicy $policy,
        private Clock $clock,
        private ConfigRepository $config,
    ) {}

    public function descriptor(): CommandDescriptor
    {
        return new CommandDescriptor(
            command: self::COMMAND,
            name: 'cloud.rename_node',
            version: 1,
            resourceType: ResourceType::Cloud,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['node_id', 'new_name'],
                'properties' => (object) [
                    'node_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'new_name' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                ],
                'additionalProperties' => false,
            ],
            verification: 'cloud_node_renamed',
            requiredPermission: 'edit',
        );
    }

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
    ): PreparedPlan {
        if ($this->policy->profile($context)->approval !== ApprovalMode::Human) {
            throw OfficeException::unsupportedContent('cloud.rename_node@1 requires human approval.');
        }

        $extra = array_diff(array_keys(get_object_vars($arguments)), ['node_id', 'new_name']);
        if ($extra !== []) {
            throw OfficeException::invalidInput('Unexpected argument for cloud.rename_node@1.');
        }

        $nodeId = $arguments->node_id ?? null;
        if (! is_string($nodeId) || $nodeId === '' || strlen($nodeId) > 255) {
            throw OfficeException::invalidInput('cloud.rename_node@1 requires a valid node_id.');
        }
        $newName = CreateCloudFolder::validateNodeName($arguments->new_name ?? null);

        $matchesMeta = $token->selectorKind === 'cloud_node_meta'
            && ($token->dependencies['node_id'] ?? null) === $nodeId;
        $matchesTree = $token->selectorKind === 'cloud_folder_tree'
            && is_array($token->dependencies['node_ids'] ?? null)
            && in_array($nodeId, $token->dependencies['node_ids'], true);
        if (! $token->completeScope || (! $matchesMeta && ! $matchesTree)) {
            throw OfficeException::preconditionFailed('Read the target cloud_node_meta or containing cloud_folder_tree first.');
        }

        $writeMode = $resource->writeMode ?? 'snapshot';
        $owner = $this->registry->ownerFor(self::COMMAND, $writeMode)
            ?? $this->registry->owner(CloudCommandOwner::KEY)
            ?? throw OfficeException::unsupportedContent();

        $ttl = $this->config->get('vaulter-ai.limits.proposal_ttl_seconds', 3600);
        $expires = $this->clock->now()->modify('+'.(is_int($ttl) && $ttl > 0 ? $ttl : 3600).' seconds');

        return new PreparedPlan(
            proposalId: (string) Str::uuid7(),
            command: self::COMMAND,
            resourceId: $resource->resourceId,
            base: $token->marker,
            approval: ApprovalMode::Human,
            summary: "Rename node {$nodeId} to “{$newName}”",
            targets: [$nodeId],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'node_id' => $nodeId,
                'previous_name' => is_string($token->dependencies['name'] ?? null) ? $token->dependencies['name'] : null,
                'new_name' => $newName,
            ],
        );
    }
}

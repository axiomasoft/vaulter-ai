<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use stdClass;
use Vaulter\Ai\Cloud\Read\CloudReader;
use Vaulter\Ai\Cloud\Writing\CloudCommandOwner;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\OfficeCommand;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Writing\HumanGatedCommand;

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
        HumanGatedCommand::assertHumanAndKeys($this->policy, $context, $arguments, self::COMMAND, ['node_id', 'new_name']);

        $nodeId = $arguments->node_id ?? null;
        if (! is_string($nodeId) || $nodeId === '' || strlen($nodeId) > 255) {
            throw OfficeException::invalidInput('cloud.rename_node@1 requires a valid node_id.');
        }
        $newName = CreateCloudFolder::validateNodeName($arguments->new_name ?? null);

        $node = CloudReader::nodeFromToken($token, $nodeId);
        $location = $node['parent_name'] !== null ? " in “{$node['parent_name']}”" : '';

        return HumanGatedCommand::plan(
            $this->registry, $this->clock, $this->config,
            self::COMMAND, CloudCommandOwner::KEY, $resource, $token,
            "Rename {$node['kind']} “{$node['name']}”{$location} to “{$newName}”", [$nodeId],
            ['node_id' => $nodeId, 'previous_name' => $node['name'], 'node_kind' => $node['kind'], 'parent_id' => $node['parent_id'], 'parent_name' => $node['parent_name'], 'new_name' => $newName],
        );
    }
}

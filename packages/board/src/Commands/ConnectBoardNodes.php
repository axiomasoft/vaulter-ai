<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use stdClass;
use Vaulter\Ai\Board\Writing\BoardCommandOwner;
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
 * Human-gated command creating a directed edge between two board nodes (`board.connect_nodes@1`).
 */
final readonly class ConnectBoardNodes implements OfficeCommand
{
    public const string COMMAND = 'board.connect_nodes@1';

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
            name: 'board.connect_nodes',
            version: 1,
            resourceType: ResourceType::Board,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['from_node_id', 'to_node_id'],
                'properties' => (object) [
                    'from_node_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'to_node_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'label' => (object) ['type' => 'string', 'maxLength' => 512],
                ],
                'additionalProperties' => false,
            ],
            verification: 'board_edge_persisted',
            requiredPermission: 'edit',
        );
    }

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
    ): PreparedPlan {
        HumanGatedCommand::assertHumanAndKeys($this->policy, $context, $arguments, self::COMMAND, ['from_node_id', 'to_node_id', 'label']);

        $fromNodeId = $arguments->from_node_id ?? null;
        $toNodeId = $arguments->to_node_id ?? null;
        $label = property_exists($arguments, 'label') ? $arguments->label : null;

        if (! is_string($fromNodeId) || $fromNodeId === '' || strlen($fromNodeId) > 255
            || ! is_string($toNodeId) || $toNodeId === '' || strlen($toNodeId) > 255
            || $fromNodeId === $toNodeId
            || ($label !== null && (! is_string($label) || strlen($label) > 512 || ! mb_check_encoding($label, 'UTF-8')))) {
            throw OfficeException::invalidInput('Invalid arguments for board.connect_nodes@1.');
        }

        $nodeIds = $token->dependencies['node_ids'] ?? null;
        if (! $token->completeScope || $token->selectorKind !== 'board_frame'
            || ! is_array($nodeIds)
            || ! in_array($fromNodeId, $nodeIds, true)
            || ! in_array($toNodeId, $nodeIds, true)) {
            throw OfficeException::preconditionFailed('Read a board_frame containing both nodes before preparing board.connect_nodes@1.');
        }

        return HumanGatedCommand::plan(
            $this->registry, $this->clock, $this->config,
            self::COMMAND, BoardCommandOwner::KEY, $resource, $token,
            "Connect board node {$fromNodeId} to {$toNodeId}", [$fromNodeId, $toNodeId],
            ['from_node_id' => $fromNodeId, 'to_node_id' => $toNodeId, 'label' => $label],
        );
    }
}

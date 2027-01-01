<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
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
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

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
        if ($this->policy->profile($context)->approval !== ApprovalMode::Human) {
            throw OfficeException::unsupportedContent('board.connect_nodes@1 requires human approval.');
        }

        $extra = array_diff(array_keys(get_object_vars($arguments)), ['from_node_id', 'to_node_id', 'label']);
        if ($extra !== []) {
            throw OfficeException::invalidInput('Unexpected argument for board.connect_nodes@1.');
        }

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

        $writeMode = $resource->writeMode ?? 'snapshot';
        $owner = $this->registry->ownerFor(self::COMMAND, $writeMode)
            ?? $this->registry->owner(BoardCommandOwner::KEY)
            ?? throw OfficeException::unsupportedContent();

        $ttl = $this->config->get('vaulter-ai.limits.proposal_ttl_seconds', 3600);
        $expires = $this->clock->now()->modify('+'.(is_int($ttl) && $ttl > 0 ? $ttl : 3600).' seconds');

        return new PreparedPlan(
            proposalId: (string) Str::uuid7(),
            command: self::COMMAND,
            resourceId: $resource->resourceId,
            base: $token->marker,
            approval: ApprovalMode::Human,
            summary: "Connect board node {$fromNodeId} to {$toNodeId}",
            targets: [$fromNodeId, $toNodeId],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'from_node_id' => $fromNodeId,
                'to_node_id' => $toNodeId,
                'label' => $label,
            ],
        );
    }
}

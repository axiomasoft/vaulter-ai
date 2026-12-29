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
 * Human-gated command creating a new node on a board (`board.add_node@1`).
 */
final readonly class AddBoardNode implements OfficeCommand
{
    public const string COMMAND = 'board.add_node@1';

    /** @var list<string> */
    private const array NODE_TYPES = ['sticky', 'shape', 'text', 'frame'];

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
            name: 'board.add_node',
            version: 1,
            resourceType: ResourceType::Board,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['node_type', 'label'],
                'properties' => (object) [
                    'node_type' => (object) ['enum' => self::NODE_TYPES],
                    'label' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 4096],
                    'frame_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'x' => (object) ['type' => 'integer', 'minimum' => -100000, 'maximum' => 100000],
                    'y' => (object) ['type' => 'integer', 'minimum' => -100000, 'maximum' => 100000],
                    'width' => (object) ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                    'height' => (object) ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                ],
                'additionalProperties' => false,
            ],
            verification: 'board_node_persisted',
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
            throw OfficeException::unsupportedContent('board.add_node@1 requires human approval.');
        }

        $extra = array_diff(array_keys(get_object_vars($arguments)), ['node_type', 'label', 'frame_id', 'x', 'y', 'width', 'height']);
        if ($extra !== []) {
            throw OfficeException::invalidInput('Unexpected argument for board.add_node@1.');
        }

        $nodeType = $arguments->node_type ?? null;
        $label = $arguments->label ?? null;
        $frameId = property_exists($arguments, 'frame_id') ? $arguments->frame_id : null;
        $x = property_exists($arguments, 'x') ? $arguments->x : null;
        $y = property_exists($arguments, 'y') ? $arguments->y : null;
        $width = property_exists($arguments, 'width') ? $arguments->width : null;
        $height = property_exists($arguments, 'height') ? $arguments->height : null;

        if (! is_string($nodeType) || ! in_array($nodeType, self::NODE_TYPES, true)
            || ! is_string($label) || $label === '' || strlen($label) > 4096 || ! mb_check_encoding($label, 'UTF-8')
            || ($frameId !== null && (! is_string($frameId) || $frameId === '' || strlen($frameId) > 255))
            || ($x !== null && (! is_int($x) || $x < -100000 || $x > 100000))
            || ($y !== null && (! is_int($y) || $y < -100000 || $y > 100000))
            || ($width !== null && (! is_int($width) || $width < 1 || $width > 10000))
            || ($height !== null && (! is_int($height) || $height < 1 || $height > 10000))) {
            throw OfficeException::invalidInput('Invalid arguments for board.add_node@1.');
        }

        if (! $token->completeScope || ! in_array($token->selectorKind, ['board_outline', 'board_frame'], true)) {
            throw OfficeException::preconditionFailed('Read board_outline or board_frame before preparing board.add_node@1.');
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
            summary: "Add {$nodeType} node “{$label}”",
            targets: [$frameId ?? 'board:root'],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'node_type' => $nodeType,
                'label' => $label,
                'frame_id' => $frameId,
                'x' => $x,
                'y' => $y,
                'width' => $width,
                'height' => $height,
            ],
        );
    }
}

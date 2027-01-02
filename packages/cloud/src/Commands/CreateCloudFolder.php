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
 * Human-gated command creating a subfolder inside an authorized Cloud folder (`cloud.create_folder@1`).
 */
final readonly class CreateCloudFolder implements OfficeCommand
{
    public const string COMMAND = 'cloud.create_folder@1';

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
            name: 'cloud.create_folder',
            version: 1,
            resourceType: ResourceType::Cloud,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['parent_id', 'name'],
                'properties' => (object) [
                    'parent_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'name' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                ],
                'additionalProperties' => false,
            ],
            verification: 'cloud_folder_created',
            requiredPermission: 'edit',
        );
    }

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
    ): PreparedPlan {
        HumanGatedCommand::assertHumanAndKeys($this->policy, $context, $arguments, self::COMMAND, ['parent_id', 'name']);

        $parentId = $arguments->parent_id ?? null;
        if (! is_string($parentId) || $parentId === '' || strlen($parentId) > 255) {
            throw OfficeException::invalidInput('cloud.create_folder@1 requires a valid parent_id.');
        }
        $name = self::validateNodeName($arguments->name ?? null);

        $parent = CloudReader::nodeFromToken($token, $parentId);
        if ($parent['kind'] !== 'folder') {
            throw OfficeException::preconditionFailed('cloud.create_folder@1 requires a folder as its parent.');
        }

        return HumanGatedCommand::plan(
            $this->registry, $this->clock, $this->config,
            self::COMMAND, CloudCommandOwner::KEY, $resource, $token,
            "Create folder “{$name}” under “{$parent['name']}”", [$parentId],
            ['parent_id' => $parentId, 'previous_name' => $parent['name'], 'node_kind' => $parent['kind'], 'previous_parent_id' => $parent['parent_id'], 'name' => $name],
        );
    }

    public static function validateNodeName(mixed $raw): string
    {
        if (! is_string($raw) || $raw === '' || strlen($raw) > 255 || ! mb_check_encoding($raw, 'UTF-8')) {
            throw OfficeException::invalidInput('Cloud node name must be valid UTF-8 (1..255 bytes).');
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed !== $raw || $trimmed === '.' || $trimmed === '..'
            || str_contains($raw, '/') || str_contains($raw, '\\') || str_contains($raw, '..')
            || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw OfficeException::invalidInput('Cloud node name contains forbidden path or control characters.');
        }

        return $raw;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use stdClass;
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
use Vaulter\Ai\Slides\Writing\SlidesCommandOwner;

/**
 * Human-gated command updating speaker notes on a slide (`slides.update_notes@1`).
 */
final readonly class UpdateSlideNotes implements OfficeCommand
{
    public const string COMMAND = 'slides.update_notes@1';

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
            name: 'slides.update_notes',
            version: 1,
            resourceType: ResourceType::Slides,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['slide_id', 'notes'],
                'properties' => (object) [
                    'slide_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'notes' => (object) ['type' => 'string', 'maxLength' => 16384],
                ],
                'additionalProperties' => false,
            ],
            verification: 'slide_notes_persisted',
            requiredPermission: 'edit',
        );
    }

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
    ): PreparedPlan {
        HumanGatedCommand::assertHumanAndKeys($this->policy, $context, $arguments, self::COMMAND, ['slide_id', 'notes']);

        $slideId = $arguments->slide_id ?? null;
        $notes = $arguments->notes ?? null;
        if (! is_string($slideId) || $slideId === '' || strlen($slideId) > 255
            || ! is_string($notes) || strlen($notes) > 16384 || ! mb_check_encoding($notes, 'UTF-8')) {
            throw OfficeException::invalidInput('Invalid arguments for slides.update_notes@1.');
        }

        $previousNotes = $token->dependencies['notes'] ?? null;
        if (! $token->completeScope || $token->selectorKind !== 'slide_notes'
            || ($token->dependencies['slide_id'] ?? null) !== $slideId
            || ! is_string($previousNotes)) {
            throw OfficeException::preconditionFailed('Read slide_notes for the target slide first.');
        }

        return HumanGatedCommand::plan(
            $this->registry, $this->clock, $this->config,
            self::COMMAND, SlidesCommandOwner::KEY, $resource, $token,
            "Update speaker notes on slide {$slideId}", [$slideId],
            ['slide_id' => $slideId, 'previous_notes' => $previousNotes, 'notes' => $notes],
        );
    }
}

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
 * Human-gated command replacing exact text inside a slide shape (`slides.replace_text@1`).
 */
final readonly class ReplaceSlideText implements OfficeCommand
{
    public const string COMMAND = 'slides.replace_text@1';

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
            name: 'slides.replace_text',
            version: 1,
            resourceType: ResourceType::Slides,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['slide_id', 'shape_id', 'expected', 'replacement'],
                'properties' => (object) [
                    'slide_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'shape_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'expected' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 8192],
                    'replacement' => (object) ['type' => 'string', 'maxLength' => 8192],
                ],
                'additionalProperties' => false,
            ],
            verification: 'slide_text_exact',
            requiredPermission: 'edit',
        );
    }

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
    ): PreparedPlan {
        HumanGatedCommand::assertHumanAndKeys($this->policy, $context, $arguments, self::COMMAND, ['slide_id', 'shape_id', 'expected', 'replacement']);

        $slideId = $arguments->slide_id ?? null;
        $shapeId = $arguments->shape_id ?? null;
        $expected = $arguments->expected ?? null;
        $replacement = $arguments->replacement ?? null;
        if (! is_string($slideId) || $slideId === '' || strlen($slideId) > 255
            || ! is_string($shapeId) || $shapeId === '' || strlen($shapeId) > 255
            || ! is_string($expected) || $expected === '' || strlen($expected) > 8192 || ! mb_check_encoding($expected, 'UTF-8')
            || ! is_string($replacement) || strlen($replacement) > 8192 || ! mb_check_encoding($replacement, 'UTF-8')) {
            throw OfficeException::invalidInput('Invalid arguments for slides.replace_text@1.');
        }

        if (! $token->completeScope || $token->selectorKind !== 'slide_detail'
            || ($token->dependencies['slide_id'] ?? null) !== $slideId) {
            throw OfficeException::preconditionFailed('Read the target slide_detail before preparing slides.replace_text@1.');
        }

        $shapeTexts = $token->dependencies['shape_texts'] ?? null;
        if (is_array($shapeTexts)) {
            $currentText = $shapeTexts[$shapeId] ?? null;
            if (! is_string($currentText) || substr_count($currentText, $expected) !== 1) {
                throw OfficeException::preconditionFailed('Expected text must match uniquely in the target shape.');
            }
        }

        return HumanGatedCommand::plan(
            $this->registry, $this->clock, $this->config,
            self::COMMAND, SlidesCommandOwner::KEY, $resource, $token,
            "Replace text on slide {$slideId} shape {$shapeId}", [$slideId.':'.$shapeId],
            ['slide_id' => $slideId, 'shape_id' => $shapeId, 'expected' => $expected, 'replacement' => $replacement],
        );
    }
}

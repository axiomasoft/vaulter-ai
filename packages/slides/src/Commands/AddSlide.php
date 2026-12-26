<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides\Commands;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use stdClass;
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
use Vaulter\Ai\Slides\Writing\SlidesCommandOwner;

/**
 * Human-gated command appending or inserting a new slide (`slides.add_slide@1`).
 */
final readonly class AddSlide implements OfficeCommand
{
    public const string COMMAND = 'slides.add_slide@1';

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
            name: 'slides.add_slide',
            version: 1,
            resourceType: ResourceType::Slides,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['title'],
                'properties' => (object) [
                    'title' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 512],
                    'layout' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                    'after_slide_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'notes' => (object) ['type' => 'string', 'maxLength' => 16384],
                ],
                'additionalProperties' => false,
            ],
            verification: 'slide_added',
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
            throw OfficeException::unsupportedContent('slides.add_slide@1 requires human approval.');
        }

        $extra = array_diff(array_keys(get_object_vars($arguments)), ['title', 'layout', 'after_slide_id', 'notes']);
        if ($extra !== []) {
            throw OfficeException::invalidInput('Unexpected argument for slides.add_slide@1.');
        }

        $title = $arguments->title ?? null;
        $layout = property_exists($arguments, 'layout') ? $arguments->layout : null;
        $afterSlideId = property_exists($arguments, 'after_slide_id') ? $arguments->after_slide_id : null;
        $notes = property_exists($arguments, 'notes') ? $arguments->notes : null;

        if (! is_string($title) || $title === '' || strlen($title) > 512 || ! mb_check_encoding($title, 'UTF-8')
            || ($layout !== null && (! is_string($layout) || $layout === '' || strlen($layout) > 128))
            || ($afterSlideId !== null && (! is_string($afterSlideId) || $afterSlideId === '' || strlen($afterSlideId) > 255))
            || ($notes !== null && (! is_string($notes) || strlen($notes) > 16384 || ! mb_check_encoding($notes, 'UTF-8')))) {
            throw OfficeException::invalidInput('Invalid arguments for slides.add_slide@1.');
        }

        if (! $token->completeScope || $token->selectorKind !== 'slides_outline') {
            throw OfficeException::preconditionFailed('Read the complete slides_outline before preparing slides.add_slide@1.');
        }

        $writeMode = $resource->writeMode ?? 'snapshot';
        $owner = $this->registry->ownerFor(self::COMMAND, $writeMode)
            ?? $this->registry->owner(SlidesCommandOwner::KEY)
            ?? throw OfficeException::unsupportedContent();

        $ttl = $this->config->get('vaulter-ai.limits.proposal_ttl_seconds', 3600);
        $expires = $this->clock->now()->modify('+'.(is_int($ttl) && $ttl > 0 ? $ttl : 3600).' seconds');

        return new PreparedPlan(
            proposalId: (string) Str::uuid7(),
            command: self::COMMAND,
            resourceId: $resource->resourceId,
            base: $token->marker,
            approval: ApprovalMode::Human,
            summary: "Add slide “{$title}”",
            targets: [$afterSlideId ?? 'deck:end'],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'title' => $title,
                'layout' => $layout,
                'after_slide_id' => $afterSlideId,
                'notes' => $notes,
            ],
        );
    }
}

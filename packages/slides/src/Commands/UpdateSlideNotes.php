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
        if ($this->policy->profile($context)->approval !== ApprovalMode::Human) {
            throw OfficeException::unsupportedContent('slides.update_notes@1 requires human approval.');
        }

        $extra = array_diff(array_keys(get_object_vars($arguments)), ['slide_id', 'notes']);
        if ($extra !== []) {
            throw OfficeException::invalidInput('Unexpected argument for slides.update_notes@1.');
        }

        $slideId = $arguments->slide_id ?? null;
        $notes = $arguments->notes ?? null;
        if (! is_string($slideId) || $slideId === '' || strlen($slideId) > 255
            || ! is_string($notes) || strlen($notes) > 16384 || ! mb_check_encoding($notes, 'UTF-8')) {
            throw OfficeException::invalidInput('Invalid arguments for slides.update_notes@1.');
        }

        if (! $token->completeScope
            || ! in_array($token->selectorKind, ['slide_notes', 'slide_detail'], true)
            || ($token->dependencies['slide_id'] ?? null) !== $slideId) {
            throw OfficeException::preconditionFailed('Read slide_notes or slide_detail for the target slide first.');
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
            summary: "Update speaker notes on slide {$slideId}",
            targets: [$slideId],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'slide_id' => $slideId,
                'previous_notes' => is_string($token->dependencies['notes'] ?? null) ? $token->dependencies['notes'] : null,
                'notes' => $notes,
            ],
        );
    }
}

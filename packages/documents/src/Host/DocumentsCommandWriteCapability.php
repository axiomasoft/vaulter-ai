<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Host;

use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\ResolvesResourceWriteMode;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\RegistryCommandWriteCapability;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Documents\Contracts\LiveTextJournal;
use Vaulter\Documents\Data\Documents\DocumentMetadata;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;

/**
 * Enforces strict-profile journal readiness before exposing or executing text write tools
 * against resources operating in live journal mode without taking FOR UPDATE locks.
 */
final readonly class DocumentsCommandWriteCapability implements CommandWriteCapability, ResolvesResourceWriteMode
{
    private RegistryCommandWriteCapability $fallback;

    public function __construct(
        private OfficeRegistry $registry,
        private TextDocumentAccess $access,
        private ?LiveTextJournal $live = null,
        ?RegistryCommandWriteCapability $fallback = null,
        private ?ResourceDirectory $directory = null,
    ) {
        $this->fallback = $fallback ?? new RegistryCommandWriteCapability($this->registry);
    }

    public function canWrite(CallContext $context, ResourceEntry $resource, CommandDescriptor $descriptor): bool
    {
        if ($this->directory !== null && ! $this->directory instanceof VaulterResourceDirectory) {
            return $this->fallback->canWrite($context, $resource, $descriptor);
        }

        if ($resource->resourceType !== ResourceType::Text) {
            return $this->fallback->canWrite($context, $resource, $descriptor);
        }

        if ($resource->writeMode === 'snapshot') {
            return $this->registry->ownerFor($descriptor->command, 'snapshot') !== null;
        }

        $metadata = $this->resolveMetadata($context, $resource);
        if ($metadata === null) {
            return false;
        }

        $writeMode = $metadata->writeMode;
        if ($writeMode !== 'journal') {
            return $this->registry->ownerFor($descriptor->command, $writeMode) !== null;
        }

        $owner = $this->registry->ownerFor($descriptor->command, 'journal');
        if ($owner === null) {
            return false;
        }

        if ($owner instanceof LiveTextJournal) {
            return $owner->supportsLiveJournal($context, $resource, $metadata->generation, $metadata->stateVersion);
        }

        if ($descriptor->command !== AddComment::COMMAND && $this->live !== null) {
            return $this->live->supportsLiveJournal($context, $resource, $metadata->generation, $metadata->stateVersion);
        }

        return true;
    }

    public function writeMode(CallContext $context, ResourceEntry $resource): ?string
    {
        if ($resource->writeMode !== null) {
            return $resource->writeMode;
        }
        if ($resource->resourceType !== ResourceType::Text || ($this->directory !== null && ! $this->directory instanceof VaulterResourceDirectory)) {
            return null;
        }

        return $this->resolveMetadata($context, $resource)?->writeMode;
    }

    private function resolveMetadata(CallContext $context, ResourceEntry $resource): ?DocumentMetadata
    {
        try {
            return $this->access->metadata($context, $resource);
        } catch (NodeNotFoundException|OfficeException) {
            return null;
        }
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Host;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Container\Container;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\CompositeResourceDirectory;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Contracts\LiveTextJournal;
use Vaulter\Documents\Data\Documents\DocumentMetadata;
use Vaulter\Documents\Data\Snapshots\DocumentSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\DocumentContentDegradedException;
use Vaulter\Documents\Exceptions\DocumentStatePendingException;
use Vaulter\Documents\Exceptions\DocumentTypeUnavailableException;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Vaulter;

final readonly class TextDocumentAccess
{
    public function __construct(
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private ResourceDirectory $directory,
        private ?Container $container = null,
    ) {}

    public function usesDirectory(ResourceDirectory $directory): bool
    {
        return $this->directory === $directory
            || ($this->directory instanceof CompositeResourceDirectory && in_array($directory, $this->directory->directories(), true));
    }

    public function resource(CallContext $context, string $resourceId): ResourceEntry
    {
        return $this->directory->findAccessible($context, $resourceId) ?? throw OfficeException::resourceUnavailable();
    }

    public function drive(CallContext $context, ResourceEntry $resource): DriveHandle
    {
        $actor = $context->actor;
        $driveId = $resource->driveId ?? $context->driveId;
        $drive = $driveId !== null ? $this->vaulter->findDriveById($driveId) : null;
        if (! $actor instanceof Authorizable || $drive === null) {
            throw OfficeException::resourceUnavailable();
        }

        return $drive->actingAs($actor);
    }

    public function content(CallContext $context, ResourceEntry $resource): DocumentSnapshot
    {
        try {
            return $this->documents->in($this->drive($context, $resource))->content($resource->resourceId);
        } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException) {
            throw OfficeException::resourceUnavailable();
        } catch (DocumentStatePendingException) {
            throw OfficeException::projectionPending();
        } catch (DocumentTypeUnavailableException|DocumentContentDegradedException) {
            throw OfficeException::unsupportedContent();
        }
    }

    /** A journal position can advance several times before the next Documents projection. */
    public function commentMarker(CallContext $context, ResourceEntry $resource, DocumentMetadata $meta): Marker
    {
        if ($meta->writeMode === 'journal' && $this->container !== null) {
            $journal = $this->container->bound(LiveTextJournal::class)
                ? $this->container->make(LiveTextJournal::class)
                : $this->container->make(OfficeRegistry::class)->ownerFor(ReplaceExact::COMMAND, 'journal');
            if ($journal instanceof LiveTextJournal) {
                return $journal->projected($context, $resource, $meta->generation, $meta->stateVersion)
                    ?? new Marker($meta->generation, $meta->stateVersion);
            }
        }

        // Snapshot-only hosts may provide a collaboration session without a strict journal owner.
        return new Marker($meta->generation, $meta->stateVersion);
    }

    public function metadata(CallContext $context, ResourceEntry $resource): DocumentMetadata
    {
        try {
            return $this->documents->in($this->drive($context, $resource))->metadata($resource->resourceId);
        } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException) {
            throw OfficeException::resourceUnavailable();
        }
    }
}

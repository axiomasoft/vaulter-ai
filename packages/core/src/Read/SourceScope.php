<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Read;

use InvalidArgumentException;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final class SourceScope
{
    /** @param  array<string, mixed>  $resolved */
    public static function assert(array $resolved, CallContext $context, ResourceEntry $resource): Marker
    {
        if (! isset($resolved['resource_id'], $resolved['tenant_id'], $resolved['subject'])) {
            throw OfficeException::invalidInput('Source must include resource_id, tenant_id and subject.');
        }

        if ($resolved['resource_id'] !== $resource->resourceId
            || $resolved['tenant_id'] !== $context->tenantId
            || $resolved['subject'] !== $context->effectiveSubject) {
            throw OfficeException::resourceUnavailable();
        }

        $generation = $resolved['generation'] ?? null;
        $position = $resolved['position'] ?? null;
        if (! is_int($generation) || ! is_int($position)) {
            throw OfficeException::invalidInput('Source must include integer generation and position.');
        }

        try {
            return new Marker($generation, $position);
        } catch (InvalidArgumentException) {
            throw OfficeException::invalidInput('Source marker is out of bounds.');
        }
    }
}

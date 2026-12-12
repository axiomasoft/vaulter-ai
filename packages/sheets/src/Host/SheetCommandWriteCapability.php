<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Host;

use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\ResolvesResourceWriteMode;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Sheets\Commands\FillFormula;
use Vaulter\Ai\Sheets\Commands\FillFormulaAddition;

final class SheetCommandWriteCapability implements CommandWriteCapability, ResolvesResourceWriteMode
{
    /** @var array<string, array{catalog: array<mixed>, supports_addition: bool}> */
    private array $catalogCache = [];

    public function __construct(
        private readonly CommandWriteCapability $fallback,
        private readonly SheetDocumentAccess $access,
        private readonly OfficeRegistry $registry,
    ) {}

    public function canWrite(CallContext $context, ResourceEntry $resource, CommandDescriptor $descriptor): bool
    {
        if (! in_array($descriptor->command, [FillFormula::COMMAND, FillFormulaAddition::COMMAND], true)) {
            return $this->fallback->canWrite($context, $resource, $descriptor);
        }

        $meta = $this->access->metadata($context, $resource);
        $writeMode = $meta?->writeMode ?? $resource->writeMode ?? 'snapshot';

        if (! $this->access->canEdit($context, $resource->resourceId)
            || ($resource->writeMode !== null && $resource->writeMode !== 'snapshot')
            || $writeMode !== 'snapshot'
            || $this->registry->ownerFor($descriptor->command, 'snapshot') === null
            || ! $this->fallback->canWrite($context, $resource, $descriptor)) {
            return false;
        }

        $versionKey = $meta !== null
            ? "{$meta->writeMode}:{$meta->generation}:{$meta->stateVersion}"
            : $writeMode;

        $cacheKey = implode("\0", [
            $context->tenantId,
            $context->projectScope,
            $context->effectiveSubject,
            $resource->driveId ?? $context->driveId ?? '',
            $resource->resourceId,
            $versionKey,
        ]);

        if (! isset($this->catalogCache[$cacheKey])) {
            if (count($this->catalogCache) >= 64) {
                array_shift($this->catalogCache);
            }
            $workbooks = $this->access->workbooks($context, $resource);
            $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($resource->resourceId));
            $this->catalogCache[$cacheKey] = [
                'catalog' => $catalog,
                'supports_addition' => $workbooks->supportsAddition(),
            ];
        }

        $entry = $this->catalogCache[$cacheKey];

        return is_array($entry['catalog']['commands'] ?? null)
            && in_array('fill_formula', $entry['catalog']['commands'], true)
            && ($descriptor->command !== FillFormulaAddition::COMMAND || $entry['supports_addition']);
    }

    public function writeMode(CallContext $context, ResourceEntry $resource): ?string
    {
        if ($resource->writeMode !== null && $resource->writeMode !== 'snapshot') {
            return $resource->writeMode;
        }

        $meta = $this->access->metadata($context, $resource);
        if ($meta !== null) {
            return $meta->writeMode;
        }

        if ($resource->writeMode !== null) {
            return $resource->writeMode;
        }

        return $this->fallback instanceof ResolvesResourceWriteMode
            ? $this->fallback->writeMode($context, $resource)
            : null;
    }
}

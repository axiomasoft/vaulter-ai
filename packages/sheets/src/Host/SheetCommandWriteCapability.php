<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Host;

use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Sheets\Commands\FillFormula;
use Vaulter\Ai\Sheets\Commands\FillFormulaAddition;

final readonly class SheetCommandWriteCapability implements CommandWriteCapability
{
    public function __construct(
        private CommandWriteCapability $fallback,
        private SheetDocumentAccess $access,
        private OfficeRegistry $registry,
    ) {}

    public function canWrite(CallContext $context, ResourceEntry $resource, CommandDescriptor $descriptor): bool
    {
        if (! in_array($descriptor->command, [FillFormula::COMMAND, FillFormulaAddition::COMMAND], true)) {
            return $this->fallback->canWrite($context, $resource, $descriptor);
        }

        if (! $this->access->canEdit($context, $resource->resourceId)
            || ($resource->writeMode ?? 'snapshot') !== 'snapshot'
            || $this->registry->ownerFor($descriptor->command, 'snapshot') === null
            || ! $this->fallback->canWrite($context, $resource, $descriptor)) {
            return false;
        }

        $workbooks = $this->access->workbooks($context, $resource);
        $catalog = WorkbookProblemMapper::call(static fn (): array => $workbooks->catalog($resource->resourceId));

        return is_array($catalog['commands'] ?? null) && in_array('fill_formula', $catalog['commands'], true)
            && ($descriptor->command !== FillFormulaAddition::COMMAND || $workbooks->supportsAddition());
    }
}

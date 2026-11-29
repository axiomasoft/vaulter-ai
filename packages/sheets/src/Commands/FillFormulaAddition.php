<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Commands;

use stdClass;
use Vaulter\Ai\Core\Contracts\OfficeCommand;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;

final readonly class FillFormulaAddition implements OfficeCommand
{
    public const string COMMAND = 'sheet.fill_formula@2';

    public function __construct(private PrepareFormula $preparer) {}

    public function descriptor(): CommandDescriptor
    {
        return BinaryFormula::Add->descriptor(self::COMMAND, 2);
    }

    public function prepare(CallContext $context, ResourceEntry $resource, ReadTokenRecord $token, stdClass $arguments): PreparedPlan
    {
        return $this->preparer->prepare($context, $resource, $token, $arguments, self::COMMAND, BinaryFormula::Add);
    }
}

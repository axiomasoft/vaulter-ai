<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Commands;

use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;

enum BinaryFormula: string
{
    case Add = 'add';
    case Subtract = 'subtract';

    public function symbol(): string
    {
        return $this === self::Add ? '+' : '-';
    }

    public function expected(int|float $left, int|float $right): int|float
    {
        return $this === self::Add ? $left + $right : $left - $right;
    }

    public static function fromPlan(string $command, mixed $op): self
    {
        return match (true) {
            $command === FillFormula::COMMAND && ($op === null || $op === 'subtract') => self::Subtract,
            $command === FillFormulaAddition::COMMAND && $op === 'add' => self::Add,
            default => throw OfficeException::preconditionFailed('Sealed formula operation does not match its command.'),
        };
    }

    public function descriptor(string $command, int $version): CommandDescriptor
    {
        return new CommandDescriptor(
            command: $command,
            name: 'sheet.fill_formula',
            version: $version,
            resourceType: ResourceType::Sheet,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['sheet_id', 'table_id', 'scope', 'destination_column_id', 'expression'],
                'properties' => (object) [
                    'sheet_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'table_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'scope' => (object) ($this === self::Add
                        ? ['type' => 'string', 'const' => 'fixed_members']
                        : ['type' => 'string', 'enum' => ['fixed_members', 'current_rows']]),
                    'destination_column_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'expression' => (object) [
                        'type' => 'object',
                        'required' => ['op', 'left_column_id', 'right_column_id'],
                        'properties' => (object) [
                            'op' => (object) ($this === self::Add ? ['type' => 'string', 'const' => $this->value] : ['const' => $this->value]),
                            'left_column_id' => (object) ['type' => 'string', 'minLength' => 1],
                            'right_column_id' => (object) ['type' => 'string', 'minLength' => 1],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'additionalProperties' => false,
            ],
            verification: 'formula_and_values',
            requiredPermission: 'edit',
        );
    }
}

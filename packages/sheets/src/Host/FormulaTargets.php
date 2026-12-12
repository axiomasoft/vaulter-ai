<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Host;

use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/** The host directory may restrict formula writes to a subset of otherwise editable rows. */
final class FormulaTargets
{
    /** @param list<string> $rows
     * @return list<string>
     */
    public static function protectedRows(ResourceEntry $resource, string $table, array $rows): array
    {
        if (! array_key_exists('protected_formula_rows', $resource->metadata)) {
            return [];
        }
        $policy = $resource->metadata['protected_formula_rows'];
        if (! is_array($policy)) {
            throw OfficeException::resourceUnavailable();
        }
        $restricted = array_key_exists($table, $policy) ? $policy[$table] : [];
        if (! is_array($restricted) || ! array_is_list($restricted)
            || array_any($restricted, static fn (mixed $id): bool => ! is_string($id) || $id === '')) {
            throw OfficeException::resourceUnavailable();
        }

        return array_values(array_intersect($rows, $restricted));
    }
}

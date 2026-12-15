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
        $targetsByTable = [];
        foreach ($policy as $id => $restricted) {
            if (! is_string($id) || trim($id) === '' || ! is_array($restricted) || ! array_is_list($restricted)) {
                throw OfficeException::resourceUnavailable();
            }
            $validated = [];
            foreach ($restricted as $row) {
                if (! is_string($row) || trim($row) === '') {
                    throw OfficeException::resourceUnavailable();
                }
                $validated[] = $row;
            }
            $targetsByTable[$id] = $validated;
        }

        return array_values(array_intersect($rows, $targetsByTable[$table] ?? []));
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Commands;

use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Sheets\Runtime\CanonicalJson;

final class FormulaSum
{
    private const int BASE = 1_000_000_000;

    private const int LIMB_WIDTH = 9;

    /** @param list<string|int|float|bool|null> $values */
    public static function of(array $values): int|float
    {
        $limbs = [];
        $sum = 0.0;
        $correction = 0.0;
        foreach ($values as $value) {
            if (! is_int($value) && ! is_float($value)) {
                continue;
            }

            $value = WorkbookProblemMapper::normalizeNumericValue($value) ?? $value;
            if ($limbs !== null) {
                if (is_int($value) || (is_finite($value) && floor($value) === $value)) {
                    self::addInteger($limbs, CanonicalJson::encode($value));
                } else {
                    $limbs = null;
                }
            }

            $next = $sum + $value;
            // Neumaier summation retains the rounding error for totals with fractional terms.
            $correction += abs($sum) >= abs($value)
                ? ($sum - $next) + $value
                : ($value - $next) + $sum;
            $sum = $next;
        }

        if ($limbs !== null) {
            $decimal = self::toDecimal($limbs);
            $integer = filter_var($decimal, FILTER_VALIDATE_INT);
            if ($integer !== false) {
                return $integer;
            }
            $sum = (float) $decimal;
        } else {
            $sum += $correction;
        }

        return WorkbookProblemMapper::normalizeNumericValue($sum)
            ?? throw OfficeException::unsupportedContent('Formula verification sum must be finite.');
    }

    public static function matches(int|float $actual, int|float $expected): bool
    {
        return is_int($actual) && is_int($expected)
            ? $actual === $expected
            : abs((float) $actual - (float) $expected) <= 1e-9;
    }

    /** @param array<int, int> $limbs */
    private static function addInteger(array &$limbs, string $decimal): void
    {
        $sign = str_starts_with($decimal, '-') ? -1 : 1;
        $parts = explode('e+', ltrim($decimal, '-'), 2);
        $digits = str_replace('.', '', $parts[0]);
        if (isset($parts[1])) {
            // Canonical scientific notation has one digit before the decimal point.
            $digits .= str_repeat('0', (int) $parts[1] + 1 - strlen($digits));
        }

        // Keep signed base-10 limbs, propagating carry before any limb can overflow.
        $carry = 0;
        $index = 0;
        for ($end = strlen($digits); $end > 0 || $carry !== 0; $end -= self::LIMB_WIDTH) {
            $start = max(0, $end - self::LIMB_WIDTH);
            $term = $end > 0 ? (int) substr($digits, $start, $end - $start) : 0;
            $column = ($limbs[$index] ?? 0) + $sign * $term + $carry;
            $limbs[$index] = $column % self::BASE;
            $carry = intdiv($column, self::BASE);
            $index++;
        }
    }

    /** @param array<int, int> $limbs */
    private static function toDecimal(array $limbs): string
    {
        // The highest nonzero limb determines the sign, even if lower limbs have opposite signs.
        while ($limbs !== [] && end($limbs) === 0) {
            array_pop($limbs);
        }
        if ($limbs === []) {
            return '0';
        }
        $sign = end($limbs) < 0 ? -1 : 1;

        $carry = 0;
        $decimal = '';
        foreach ($limbs as $limb) {
            $column = $sign * $limb + $carry;
            $carry = $column < 0 ? -1 : 0;
            $digit = $column - $carry * self::BASE;
            $decimal = str_pad((string) $digit, self::LIMB_WIDTH, '0', STR_PAD_LEFT).$decimal;
        }

        return ($sign < 0 ? '-' : '').ltrim($decimal, '0');
    }
}

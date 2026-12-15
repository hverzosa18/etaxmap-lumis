<?php

namespace App\Domain\Machinery;

use App\Models\Machinery;
use Illuminate\Support\Carbon;

/**
 * Machinery depreciation (plan Day 62). The Local Government Code (RA 7160, sec. 225) allows at
 * most 5% of the original cost a year, and keeps the remaining value at no less than 20% while
 * the machine is useful and in operation. An LGU may set its own rate and floor in LGU Settings →
 * Tax rates, within those limits; blank settings use the Code's.
 */
final class Depreciation
{
    public const CODE_RATE = 5.0;

    public const CODE_FLOOR = 20.0;

    /**
     * The LGU's rate and floor, or the Code's where it set none.
     *
     * @param  array<string, mixed>  $config  resolved LGU config
     * @return array{rate: float, floor: float, from_code: bool}
     */
    public static function settings(array $config): array
    {
        $m = is_array($config['machinery'] ?? null) ? $config['machinery'] : [];
        $rate = is_numeric($m['depreciation_percent_per_year'] ?? null) ? (float) $m['depreciation_percent_per_year'] : null;
        $floor = is_numeric($m['minimum_residual_percent'] ?? null) ? (float) $m['minimum_residual_percent'] : null;

        return [
            // Never faster than the Code allows, never below its floor.
            'rate' => min($rate ?? self::CODE_RATE, self::CODE_RATE),
            'floor' => max($floor ?? self::CODE_FLOOR, self::CODE_FLOOR),
            'from_code' => $rate === null && $floor === null,
        ];
    }

    /**
     * Whole years of use from when the machine was first operated (or acquired) to $asOf.
     */
    public static function yearsUsed(?Carbon $since, Carbon $asOf): int
    {
        if ($since === null || $since->isAfter($asOf)) {
            return 0;
        }

        return (int) $since->diffInYears($asOf);
    }

    /**
     * The machine's depreciated value as of a date.
     *
     * @param  array{rate: float, floor: float, from_code: bool}  $settings
     * @return array{original_cost: float, years_used: int, rate: float, floor: float, from_code: bool, depreciation_percent: float, remaining_percent: float, value: float, floor_reached: bool, as_of: string}
     */
    public static function value(Machinery $m, array $settings, ?Carbon $asOf = null): array
    {
        $asOf ??= now();
        $original = $m->originalCost();
        $years = self::yearsUsed($m->date_operated ?? $m->date_acquired, $asOf);
        $depreciation = min($years * $settings['rate'], 100 - $settings['floor']);
        $remaining = 100 - $depreciation;

        return [
            'original_cost' => $original,
            'years_used' => $years,
            'rate' => $settings['rate'],
            'floor' => $settings['floor'],
            'from_code' => $settings['from_code'],
            'depreciation_percent' => round($depreciation, 2),
            'remaining_percent' => round($remaining, 2),
            'value' => round($original * $remaining / 100, 2),
            'floor_reached' => $years * $settings['rate'] >= 100 - $settings['floor'],
            'as_of' => $asOf->toDateString(),
        ];
    }

    /**
     * Year by year from the first year of use until the floor, for the depreciation table.
     *
     * @param  array{rate: float, floor: float, from_code: bool}  $settings
     * @return list<array{year: int, years_used: int, remaining_percent: float, value: float}>
     */
    public static function schedule(Machinery $m, array $settings): array
    {
        $since = $m->date_operated ?? $m->date_acquired;
        if ($since === null || $settings['rate'] <= 0) {
            return [];
        }
        $original = $m->originalCost();
        $rows = [];
        $last = (int) ceil((100 - $settings['floor']) / $settings['rate']);
        for ($y = 0; $y <= min($last, 40); $y++) {
            $remaining = 100 - min($y * $settings['rate'], 100 - $settings['floor']);
            $rows[] = ['year' => $since->year + $y, 'years_used' => $y, 'remaining_percent' => round($remaining, 2), 'value' => round($original * $remaining / 100, 2)];
        }

        return $rows;
    }
}

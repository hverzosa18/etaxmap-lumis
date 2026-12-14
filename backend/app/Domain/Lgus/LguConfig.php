<?php

namespace App\Domain\Lgus;

/**
 * Defaults for lgus.config (schema: resources/schemas/lgu-config.schema.json). Stored config
 * is merged over these, so an LGU that has saved nothing yet still gets a complete config.
 */
final class LguConfig
{
    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'pin_format' => [
                'separator' => '-',
                'segments' => [
                    ['key' => 'province', 'length' => 3],
                    ['key' => 'municipality', 'length' => 2],
                    ['key' => 'barangay', 'length' => 3],
                    ['key' => 'section', 'length' => 2],
                    ['key' => 'parcel', 'length' => 3],
                ],
            ],
            // Standard classes; each LGU can rename, recolour or add its own.
            'classifications' => [
                ['code' => 'R', 'name' => 'Residential', 'color' => '#F6E7A6'],
                ['code' => 'C', 'name' => 'Commercial', 'color' => '#F2B6AE'],
                ['code' => 'I', 'name' => 'Industrial', 'color' => '#D6C6EC'],
                ['code' => 'A', 'name' => 'Agricultural', 'color' => '#CFE6C2'],
                ['code' => 'S', 'name' => 'Special', 'color' => '#BFD8F0'],
            ],
            // Rates come from each LGU's own ordinance, so there are no defaults.
            'tax_rates' => ['basic_percent' => null, 'sef_percent' => null],
            'machinery' => ['depreciation_percent_per_year' => null, 'minimum_residual_percent' => null],
            'active_smv' => null,
            // Warn when mapped and titled areas differ by more than this (plan Day 19); ignore
            // overlaps between parcels up to this many square metres when saving (plan Day 34).
            'mapping' => ['area_tolerance_percent' => 10, 'overlap_tolerance_sqm' => 1],
            // Tax map colours by status (plan Day 47); each LGU can change them.
            'map_colors' => [
                'assessment' => ['draft' => '#E2E5EA', 'unassessed' => '#F3C0BA', 'for_appraisal' => '#FFE2A8', 'assessed' => '#BFE3C9'],
                'tax' => ['paid' => '#BFD8F0', 'unpaid' => '#FFE2A8', 'delinquent' => '#F3C0BA', 'none' => '#E2E5EA'],
            ],
        ];
    }

    /**
     * Stored config merged over the defaults, one top-level key at a time.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed>
     */
    public static function resolve(?array $stored): array
    {
        $config = self::defaults();
        foreach ($stored ?? [] as $key => $value) {
            if (array_key_exists($key, $config)) {
                $config[$key] = $value;
            }
        }

        return $config;
    }

    /**
     * Regular expression a PIN must match, e.g. /^\d{3}-\d{2}-\d{3}-\d{2}-\d{3}$/.
     *
     * @param  array<string, mixed>  $config  resolved config
     */
    public static function pinPattern(array $config): string
    {
        $parts = array_map(fn (array $s) => '\d{'.(int) $s['length'].'}', $config['pin_format']['segments']);

        return '/^'.implode(preg_quote($config['pin_format']['separator'], '/'), $parts).'$/';
    }

    /**
     * Example PIN in the LGU's format, e.g. 137-14-001-01-001, for messages.
     *
     * @param  array<string, mixed>  $config  resolved config
     */
    public static function pinExample(array $config): string
    {
        $parts = array_map(fn (array $s) => str_pad('1', (int) $s['length'], '0', STR_PAD_LEFT), $config['pin_format']['segments']);

        return implode($config['pin_format']['separator'], $parts);
    }

    /**
     * A PIN typed with or without separators, in the LGU's format; null if the digits don't fit.
     *
     * @param  array<string, mixed>  $config  resolved config
     */
    public static function formatPin(string $input, array $config): ?string
    {
        $digits = preg_replace('/\D/', '', $input) ?? '';
        $lengths = array_map(fn (array $s) => (int) $s['length'], $config['pin_format']['segments']);
        if ($digits === '' || strlen($digits) !== array_sum($lengths)) {
            return null;
        }
        $parts = [];
        foreach ($lengths as $length) {
            $parts[] = substr($digits, 0, $length);
            $digits = substr($digits, $length);
        }

        return implode($config['pin_format']['separator'], $parts);
    }

    /**
     * The section number inside a formatted PIN, or null.
     *
     * @param  array<string, mixed>  $config  resolved config
     */
    public static function sectionFromPin(string $pin, array $config): ?int
    {
        $digits = preg_replace('/\D/', '', $pin) ?? '';
        $offset = 0;
        foreach ($config['pin_format']['segments'] as $segment) {
            if ($segment['key'] === 'section') {
                return (int) substr($digits, $offset, (int) $segment['length']);
            }
            $offset += (int) $segment['length'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $config  resolved config
     * @return list<string>
     */
    public static function classificationCodes(array $config): array
    {
        return array_column($config['classifications'], 'code');
    }
}

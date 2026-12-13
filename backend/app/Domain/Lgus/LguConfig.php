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
}

<?php

namespace Database\Seeders;

use App\Models\Lgu;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * City of San Juan, Metro Manila: LGU profile and its 21 barangays.
 *
 * Sources (checked 2026-12-13):
 * - City PSGC 1381400000 and correspondence code 137405000: PSA PSGC city table (as of 31 March 2023).
 * - Barangay names and 9-digit codes: barangay table on https://en.wikipedia.org/wiki/San_Juan,_Metro_Manila
 *   (which cites PSA). The 10-digit barangay codes are left empty until checked against psa.gov.ph.
 *
 * Boundaries are not seeded; they are uploaded as Shapefile/GeoJSON (plan Day 14).
 * Safe to run more than once: rows are matched on their codes and updated in place.
 */
class SanJuanCitySeeder extends Seeder
{
    public const PSGC_CODE = '1381400000';

    /** @var array<string, string> correspondence code => barangay name */
    public const BARANGAYS = [
        '137405001' => 'Addition Hills',
        '137405002' => 'Balong-Bato',
        '137405003' => 'Batis',
        '137405004' => 'Corazón de Jesús',
        '137405005' => 'Ermitaño',
        '137405006' => 'Isabelita',
        '137405007' => 'Kabayanan',
        '137405008' => 'Little Baguio',
        '137405009' => 'Maytunas',
        '137405010' => 'Onse',
        '137405011' => 'Pasadeña',
        '137405012' => 'Pedro Cruz',
        '137405013' => 'Progreso',
        '137405014' => 'Rivera',
        '137405015' => 'Saint Joseph (Halo-Halo)',
        '137405016' => 'Salapán',
        '137405017' => 'San Perfecto',
        '137405018' => 'Santa Lucia',
        '137405019' => 'Tibagan',
        '137405020' => 'West Crame',
        '137405021' => 'Greenhills',
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $lgu = Lgu::updateOrCreate(
                ['psgc_code' => self::PSGC_CODE],
                [
                    'name' => 'City of San Juan',
                    'type' => 'Highly urbanized city',
                    'province' => null, // Metro Manila cities are not under a province
                    'region' => 'National Capital Region (NCR)',
                    'correspondence_code' => '137405000',
                    'income_class' => '1st',
                    'office_name' => 'Office of the City Assessor',
                ],
            );

            foreach (self::BARANGAYS as $code => $name) {
                $lgu->barangays()->updateOrCreate(
                    ['correspondence_code' => $code],
                    ['name' => $name],
                );
            }
        });
    }
}

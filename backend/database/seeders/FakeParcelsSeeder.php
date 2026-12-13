<?php

namespace Database\Seeders;

use App\Domain\Parcels\FakeParcelGenerator;
use App\Models\Lgu;
use Illuminate\Database\Seeder;

/**
 * 2,000 fake parcels in a test barangay of the City of San Juan, for performance testing
 * (plan Day 20). Not part of DatabaseSeeder: run it on purpose with
 * php artisan db:seed --class=FakeParcelsSeeder, or use php artisan parcels:fake for options.
 */
class FakeParcelsSeeder extends Seeder
{
    public function run(): void
    {
        $lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->firstOrFail();
        $result = FakeParcelGenerator::run($lgu, 2000);
        $this->command?->info("Created {$result['parcels']} parcels and {$result['owners']} owners in \"".FakeParcelGenerator::BARANGAY_NAME.'".');
    }
}

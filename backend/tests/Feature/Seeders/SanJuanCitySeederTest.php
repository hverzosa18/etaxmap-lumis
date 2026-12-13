<?php

use App\Models\Lgu;
use Database\Seeders\SanJuanCitySeeder;

it('seeds the City of San Juan with its 21 barangays', function () {
    $this->seed(SanJuanCitySeeder::class);

    $lgu = Lgu::where('psgc_code', '1381400000')->sole();

    expect($lgu->name)->toBe('City of San Juan')
        ->and($lgu->type)->toBe('Highly urbanized city')
        ->and($lgu->barangays()->count())->toBe(21)
        ->and($lgu->barangays()->where('correspondence_code', '137405021')->value('name'))->toBe('Greenhills');
});

it('can run twice without creating duplicates', function () {
    $this->seed(SanJuanCitySeeder::class);
    $this->seed(SanJuanCitySeeder::class);

    expect(Lgu::count())->toBe(1)
        ->and(Lgu::first()->barangays()->count())->toBe(21);
});

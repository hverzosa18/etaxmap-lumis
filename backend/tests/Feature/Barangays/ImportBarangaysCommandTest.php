<?php

use App\Models\Barangay;
use App\Models\Lgu;
use Database\Seeders\SanJuanCitySeeder;

beforeEach(function () {
    $this->seed(SanJuanCitySeeder::class);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
});

/** A PSA-style CSV: other LGUs, non-barangay rows, a dropped leading zero, one new barangay. */
function psgcCsv(): string
{
    $path = tempnam(sys_get_temp_dir(), 'psgc');
    file_put_contents($path, implode("\n", [
        "\u{FEFF}10-digit PSGC,Name,Correspondence Code,Geographic Level",
        '1381400000,City of San Juan,137405000,City',
        '1381400001,Addition Hills,137405001,Bgy',
        '1381400021,Greenhills,137405021,Bgy',
        '1381400004,Corazon de Jesus,137405004,Bgy',
        '1381400099,Barangay Brand New,,Bgy',
        '1380500001,Addition Hills,137401001,Bgy',
        '0405801001,Somewhere Else,040580001,Bgy',
    ]));

    return $path;
}

it('fills in 10-digit codes, matches by name and adds new barangays', function () {
    $this->artisan('barangays:import', ['lgu' => SanJuanCitySeeder::PSGC_CODE, 'file' => psgcCsv()])
        ->expectsOutputToContain('created 1, updated 3')
        ->assertSuccessful();

    $byName = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->pluck('psgc_code', 'name');
    expect($byName['Addition Hills'])->toBe('1381400001')
        ->and($byName['Greenhills'])->toBe('1381400021')
        ->and($byName['Corazón de Jesús'])->toBe('1381400004')
        ->and($byName['Barangay Brand New'])->toBe('1381400099')
        ->and($byName)->toHaveCount(22);
});

it('changes nothing on a dry run', function () {
    $this->artisan('barangays:import', ['lgu' => SanJuanCitySeeder::PSGC_CODE, 'file' => psgcCsv(), '--dry-run' => true])
        ->expectsOutputToContain('[dry run]')
        ->assertSuccessful();

    expect(Barangay::withoutGlobalScopes()->whereNotNull('psgc_code')->count())->toBe(0);
});

it('fails clearly for a file without the needed columns', function () {
    $path = tempnam(sys_get_temp_dir(), 'bad');
    file_put_contents($path, "foo,bar\n1,2\n");

    $this->artisan('barangays:import', ['lgu' => SanJuanCitySeeder::PSGC_CODE, 'file' => $path])
        ->expectsOutputToContain('Could not find the name and PSGC code columns')
        ->assertFailed();
});

it('is safe to run twice', function () {
    $this->artisan('barangays:import', ['lgu' => SanJuanCitySeeder::PSGC_CODE, 'file' => psgcCsv()])->assertSuccessful();
    $this->artisan('barangays:import', ['lgu' => SanJuanCitySeeder::PSGC_CODE, 'file' => psgcCsv()])
        ->expectsOutputToContain('created 0, updated 0')
        ->assertSuccessful();
});

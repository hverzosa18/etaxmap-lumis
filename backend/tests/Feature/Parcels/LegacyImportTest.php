<?php

use App\Domain\Parcels\LegacyGisImport;
use App\Enums\Role;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->dump = tempnam(sys_get_temp_dir(), 'legacy').'.sql';
});

afterEach(fn () => @unlink($this->dump));

/** A 20 × 25 m lot at lng, lat as the old app stored it: hex EWKB, EPSG:3857. */
function oldShape(float $lng, float $lat, bool $bowtie = false): string
{
    $dLng = 20 / (111320 * cos(deg2rad($lat)));
    $dLat = 25 / 111320;
    $ring = $bowtie
        ? [[$lng, $lat], [$lng + $dLng, $lat + $dLat], [$lng + $dLng, $lat], [$lng, $lat + $dLat], [$lng, $lat]]
        : [[$lng, $lat], [$lng + $dLng, $lat], [$lng + $dLng, $lat + $dLat], [$lng, $lat + $dLat], [$lng, $lat]];
    $wkt = 'MULTIPOLYGON((('.implode(',', array_map(fn ($p) => "{$p[0]} {$p[1]}", $ring)).')))';

    return DB::scalar("select upper(encode(ST_AsEWKB(ST_Transform(ST_GeomFromText(?, 4326), 3857)), 'hex'))", [$wkt]);
}

/** Writes a pg_dump-style file with a san_juan_maps_09_27 COPY block. */
function oldDump(string $path, array $rows): void
{
    $lines = array_map(fn (array $r) => implode("\t", array_map(fn ($v) => $v ?? '\N', [
        $r['fid'], $r['geom'], $r['brgy_code'] ?? 21, 1500, 'San Juan City', 'Metro Manila', $r['brgy'], $r['pin'],
        1, 1, 2, null, $r['updated_at'] ?? null, null,
    ])), $rows);
    file_put_contents($path, "--\n-- PostgreSQL database dump\n--\nCOPY public.other_table (id) FROM stdin;\n1\n\\.\n"
        ."COPY public.san_juan_maps_09_27 (fid, geom, brgy_code, zip_code, city_name, provincial_name, brgy_name, pin_code, parcel_code, section_code, district, created_at, updated_at, marker) FROM stdin;\n"
        .implode("\n", $lines)."\n\\.\n");
}

it('imports old parcels with padded PINs, matched barangays and areas in square metres', function () {
    oldDump($this->dump, [
        ['fid' => 1, 'geom' => oldShape(121.0450, 14.6000), 'brgy' => 'Greenhills', 'pin' => '116-02-021-01-001'],
        ['fid' => 2, 'geom' => oldShape(121.0453, 14.6000), 'brgy' => 'Sta Lucia', 'pin' => '116-02-016-01-09'],
        ['fid' => 3, 'geom' => oldShape(121.0456, 14.6000), 'brgy' => 'Corazon De Jesus', 'pin' => '116-01-008-2-3'],
        ['fid' => 4, 'geom' => oldShape(121.0459, 14.6000), 'brgy' => 'ST Joseph (Halo Halo)', 'pin' => '116-01-010-01-004'],
    ]);

    $this->artisan('parcels:import-legacy', ['dump' => $this->dump])->assertSuccessful();

    $parcels = Parcel::withoutGlobalScopes()->with('barangay')->orderBy('source_ref')->get();
    expect($parcels->pluck('pin')->all())->toBe(['116-02-021-01-001', '116-02-016-01-009', '116-01-008-02-003', '116-01-010-01-004'])
        ->and($parcels->pluck('barangay.name')->all())->toBe(['Greenhills', 'Santa Lucia', 'Corazón de Jesús', 'Saint Joseph (Halo-Halo)'])
        ->and($parcels->pluck('source_ref')->first())->toBe('gis-app:san_juan_maps_09_27:1')
        ->and($parcels->pluck('classification')->unique()->all())->toBe([null])
        ->and($parcels->pluck('assessment_status')->unique()->all())->toBe(['unassessed'])
        ->and($parcels->pluck('section')->all())->toBe([1, 1, 2, 1]);
    // Shapes are back in WGS 84 where they were drawn, with their true area.
    expect($parcels->first()->area_sqm)->toBeGreaterThan(495.0)->toBeLessThan(505.0)
        ->and((float) DB::scalar('select ST_XMin(geom) from parcels where id = ?', [$parcels->first()->id]))->toEqualWithDelta(121.0450, 0.00001);
});

it('keeps one parcel per PIN and says why the others have none', function () {
    $shape = oldShape(121.0450, 14.6000);
    oldDump($this->dump, [
        ['fid' => 10, 'geom' => $shape, 'brgy' => 'Greenhills', 'pin' => '116-02-021-01-005', 'updated_at' => '2022-12-01 10:00:00'],
        ['fid' => 11, 'geom' => $shape, 'brgy' => 'Greenhills', 'pin' => '116-02-021-01-005'],
        ['fid' => 12, 'geom' => oldShape(121.0460, 14.6000), 'brgy' => 'Greenhills', 'pin' => '116-02-021-01-05', 'updated_at' => '2023-01-05 10:00:00'],
        ['fid' => 13, 'geom' => oldShape(121.0470, 14.6000), 'brgy' => 'Greenhills', 'pin' => '116-02-021-0001-005'],
        ['fid' => 14, 'geom' => oldShape(121.0480, 14.6000, bowtie: true), 'brgy' => 'Greenhills', 'pin' => null],
    ]);

    $this->artisan('parcels:import-legacy', ['dump' => $this->dump])->assertSuccessful();

    $byFid = Parcel::withoutGlobalScopes()->get()->keyBy(fn ($p) => (int) str($p->source_ref)->afterLast(':')->toString());
    expect($byFid->keys()->sort()->values()->all())->toBe([10, 12, 13, 14])   // 11 was an exact copy of 10
        ->and($byFid[12]->pin)->toBe('116-02-021-01-005')                      // edited most recently, keeps the PIN
        ->and($byFid[10]->pin)->toBeNull()
        ->and($byFid[10]->assessment_status)->toBe('draft')
        ->and($byFid[10]->remarks)->toContain('same PIN (116-02-021-01-005)')->toContain('old row 12')
        ->and($byFid[13]->pin)->toBeNull()
        ->and($byFid[13]->remarks)->toContain('does not fit the PIN format')
        ->and((bool) DB::scalar('select ST_IsValid(geom) from parcels where id = ?', [$byFid[14]->id]))->toBeTrue();
});

it('changes nothing on a dry run, and refuses to import twice unless replacing', function () {
    oldDump($this->dump, [['fid' => 1, 'geom' => oldShape(121.0450, 14.6000), 'brgy' => 'Greenhills', 'pin' => '116-02-021-01-001']]);

    $this->artisan('parcels:import-legacy', ['dump' => $this->dump, '--dry-run' => true])
        ->expectsOutputToContain('DRY RUN')->assertSuccessful();
    expect(Parcel::withoutGlobalScopes()->count())->toBe(0);

    $this->artisan('parcels:import-legacy', ['dump' => $this->dump])->assertSuccessful();
    $this->artisan('parcels:import-legacy', ['dump' => $this->dump])->expectsOutputToContain('--replace')->assertFailed();

    // Someone edits an imported parcel; replacing would lose that, so it needs --force.
    Parcel::withoutGlobalScopes()->first()->update(['lot_no' => '7']);
    $this->artisan('parcels:import-legacy', ['dump' => $this->dump, '--replace' => true])->expectsOutputToContain('--force')->assertFailed();
    $this->artisan('parcels:import-legacy', ['dump' => $this->dump, '--replace' => true, '--force' => true])->assertSuccessful();
    expect(Parcel::withoutGlobalScopes()->count())->toBe(1)
        ->and(Parcel::withoutGlobalScopes()->first()->lot_no)->toBeNull();
});

it('stops before importing anything when a barangay is not known', function () {
    oldDump($this->dump, [
        ['fid' => 1, 'geom' => oldShape(121.0450, 14.6000), 'brgy' => 'Greenhills', 'pin' => '116-02-021-01-001'],
        ['fid' => 2, 'geom' => oldShape(121.0453, 14.6000), 'brgy' => 'Atlantis', 'pin' => '116-02-099-01-001'],
    ]);

    $this->artisan('parcels:import-legacy', ['dump' => $this->dump])->expectsOutputToContain('Atlantis')->assertFailed();
    expect(Parcel::withoutGlobalScopes()->count())->toBe(0);
});

it('matches barangay spellings and pads PINs', function () {
    expect(LegacyGisImport::barangayKey('Sta. Lucia'))->toBe(LegacyGisImport::barangayKey('Santa Lucia'))
        ->and(LegacyGisImport::barangayKey('Pasadena'))->toBe(LegacyGisImport::barangayKey('Pasadeña'))
        ->and(LegacyGisImport::barangayKey('Balong Bato'))->toBe(LegacyGisImport::barangayKey('Balong-Bato'))
        ->and(LegacyGisImport::padPin('116-2-18-1-9', [3, 2, 3, 2, 3], '-'))->toBe('116-02-018-01-009')
        ->and(LegacyGisImport::padPin('116-02-018-01', [3, 2, 3, 2, 3], '-'))->toBeNull()
        ->and(LegacyGisImport::padPin('1160-02-018-01-001', [3, 2, 3, 2, 3], '-'))->toBeNull();
});

it('finds parcels that are not classified yet', function () {
    oldDump($this->dump, [['fid' => 1, 'geom' => oldShape(121.0450, 14.6000), 'brgy' => 'Greenhills', 'pin' => '116-02-021-01-001']]);
    $this->artisan('parcels:import-legacy', ['dump' => $this->dump])->assertSuccessful();
    $viewer = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $viewer->setLguRole(Role::Viewer);

    $this->actingAs($viewer)->getJson('/api/parcels?filter[classification]=none')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.classification', null)
        ->assertJsonPath('data.0.source_ref', 'gis-app:san_juan_maps_09_27:1');
    $this->actingAs($viewer)->getJson('/api/parcels?filter[classification]=R')->assertJsonCount(0, 'data');
});

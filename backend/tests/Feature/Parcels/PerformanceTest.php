<?php

use App\Domain\Parcels\FakeParcelGenerator;
use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;

/*
 * Plan Day 25. The 20,000-parcel check is slow, so it runs only when asked:
 *   docker compose exec -e PERF=1 app ./vendor/bin/pest tests/Feature/Parcels/PerformanceTest.php
 * The query-count checks run every time.
 */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->viewer = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->viewer->setLguRole(Role::Viewer);
});

/** Number of SQL queries a request runs. */
function queriesFor(callable $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('runs the same number of queries for 5 parcels as for 60 (no N+1)', function () {
    $barangay = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->first();
    $make = fn (int $n) => Parcel::factory()->count($n)->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $barangay->id]);
    $list = fn () => $this->actingAs($this->viewer)->getJson('/api/parcels?per_page=100')->assertOk();
    $map = fn () => $this->actingAs($this->viewer)->get('/api/parcels/map?bbox=121,14.5,121.1,14.7&zoom=17')->assertOk();

    $make(5);
    // The first request also loads the user's roles and the LGU settings, which are then cached.
    $list();
    $map();
    [$listFew, $mapFew] = [queriesFor($list), queriesFor($map)];
    $make(55);

    expect(queriesFor($list))->toBe($listFew)
        ->and(queriesFor($map))->toBe($mapFew);
});

it('serves 20,000 parcels quickly enough for slow 3G', function () {
    $started = microtime(true);
    $result = FakeParcelGenerator::run($this->lgu, 20000, [121.05, 14.595]);
    $generated = microtime(true) - $started;
    $extent = DB::selectOne('select ST_XMin(e) w, ST_YMin(e) s, ST_XMax(e) e, ST_YMax(e) n from (select ST_Extent(geom) e from parcels) x');

    // Views like the tax map's at 1600 × 900 px, centred on the fake barangay and filled with
    // parcels edge to edge (a worst case), with the margin the map adds (lib/viewport.ts
    // LOAD_MARGIN). The map draws parcels from zoom 17 (MIN_PARCEL_ZOOM); 16 is for comparison.
    $centre = [($extent->w + $extent->e) / 2, ($extent->s + $extent->n) / 2];
    $grow = 1 + 2 * 0.1;
    $rows = [];
    foreach ([16, 17, 18, 19] as $zoom) {
        $degPerPx = 360 / (256 * 2 ** $zoom);
        $halfW = 800 * $degPerPx * $grow;
        $halfH = 450 * $degPerPx * $grow;
        $bbox = implode(',', [$centre[0] - $halfW, $centre[1] - $halfH, $centre[0] + $halfW, $centre[1] + $halfH]);

        $t = microtime(true);
        $body = $this->actingAs($this->viewer)->get("/api/parcels/map?bbox={$bbox}&zoom={$zoom}")->assertOk()->getContent();
        $ms = (microtime(true) - $t) * 1000;
        $json = json_decode($body, true);
        $gzip = strlen(gzencode($body, 6));
        $rows[] = [$zoom, count($json['features']), $json['truncated'], round($ms), round(strlen($body) / 1024), round($gzip / 1024), round($gzip / 1024 / 50, 1)];
        expect($ms)->toBeLessThan(3000);
        if ($zoom >= 17) {
            expect($gzip / 1024 / 50)->toBeLessThan(4.0); // seconds on slow 3G
        }
    }

    fwrite(STDERR, sprintf("\n20,000 parcels generated in %.1f s (%d parcels).\n", $generated, $result['parcels']));
    fwrite(STDERR, "zoom  parcels  truncated  server ms  raw KB  gzip KB  slow-3G s (50 KB/s)\n");
    foreach ($rows as $r) {
        fwrite(STDERR, vsprintf("%4d  %7d  %9s  %9d  %6d  %7d  %6.1f\n", [$r[0], $r[1], $r[2] ? 'yes' : 'no', $r[3], $r[4], $r[5], $r[6]]));
    }

    // The registry list and a PIN lookup stay fast with 20,000 rows.
    $t = microtime(true);
    $this->actingAs($this->viewer)->getJson('/api/parcels?filter[q]=reyes&per_page=50')->assertOk();
    $this->actingAs($this->viewer)->getJson('/api/parcels/by-pin/'.Parcel::withoutGlobalScopes()->value('pin'))->assertOk();
    $listMs = (microtime(true) - $t) * 1000;
    fwrite(STDERR, sprintf("Owner-name search + PIN lookup: %d ms\n", $listMs));
    expect($listMs)->toBeLessThan(2000);
})->skip(fn () => ! env('PERF'), 'Set PERF=1 to run the 20,000-parcel check');

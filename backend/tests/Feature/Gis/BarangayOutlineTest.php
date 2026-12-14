<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Models\Audit;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->west = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Batis')->sole();
    $this->east = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Tibagan')->sole();
});

/**
 * Two blocks of 20 × 25 m lots with a 12 m street between them: Batis to the west, Tibagan
 * to the east, plus one Tibagan lot mis-coded inside Batis (a stray piece).
 */
function lotsAcrossAStreet(Lgu $lgu, Barangay $west, Barangay $east): void
{
    [$lng0, $lat0] = [121.0300, 14.6000];
    $dLng = fn (float $m) => $m / (111320 * cos(deg2rad($lat0)));
    $dLat = fn (float $m) => $m / 111320;
    $lot = function (float $x, float $y) use ($lng0, $lat0, $dLng, $dLat) {
        [$a, $b, $c, $d] = [$lng0 + $dLng($x), $lat0 + $dLat($y), $lng0 + $dLng($x + 20), $lat0 + $dLat($y + 25)];

        return "MULTIPOLYGON((({$a} {$b},{$c} {$b},{$c} {$d},{$a} {$d},{$a} {$b})))";
    };
    $rows = [];
    for ($i = 0; $i < 4; $i++) {
        for ($j = 0; $j < 4; $j++) {
            $rows[] = [$west->id, $lot($i * 20, $j * 25)];
            $rows[] = [$east->id, $lot(80 + 12 + $i * 20, $j * 25)];
        }
    }
    $rows[1] = [$east->id, $rows[1][1]]; // a Tibagan lot inside the Batis block
    foreach ($rows as [$barangayId, $wkt]) {
        DB::insert('insert into parcels (lgu_id, barangay_id, geom, created_at, updated_at) values (?, ?, ST_GeomFromText(?, 4326), now(), now())', [$lgu->id, $barangayId, $wkt]);
    }
}

it('traces one outline per barangay that share an edge down the street', function () {
    config(['audit.console' => true]);
    lotsAcrossAStreet($this->lgu, $this->west, $this->east);

    $this->artisan('barangays:trace-outlines')->expectsOutputToContain('2 barangay outlines traced')->assertSuccessful();

    $rows = DB::select('select name, boundary_source, ST_NumGeometries(boundary) as parts, ST_IsValid(boundary) as valid,
            ST_Area(boundary::geography) as area, ST_X(ST_Centroid(boundary)) as x
        from barangays where boundary is not null order by name');
    expect(array_column($rows, 'name'))->toBe(['Batis', 'Tibagan'])
        ->and(array_unique(array_column($rows, 'boundary_source')))->toBe(['traced'])
        ->and(array_column($rows, 'parts'))->toBe([1, 1])                // the stray lot went to Batis
        ->and(array_column($rows, 'valid'))->toBe([true, true])
        ->and($rows[0]->x)->toBeLessThan($rows[1]->x);
    // Each block is 80 × 100 m = 8,000 m²; each outline also takes half the street.
    expect($rows[0]->area)->toBeGreaterThan(8000.0)->toBeLessThan(9500.0)
        ->and($rows[1]->area)->toBeGreaterThan(8000.0)->toBeLessThan(9500.0);
    // Shared edge: no overlap, no gap wider than rounding.
    $overlap = (float) DB::scalar('select ST_Area(ST_Intersection(a.boundary, b.boundary)::geography) from barangays a, barangays b where a.id = ? and b.id = ?', [$this->west->id, $this->east->id]);
    // Holes left between the two outlines once merged.
    $gap = (float) DB::scalar('select coalesce(sum(ST_Area(ST_MakePolygon(ST_InteriorRingN(d.geom, n))::geography)), 0)
        from ST_Dump((select ST_Union(boundary) from barangays where boundary is not null)) d, generate_series(1, ST_NumInteriorRings(d.geom)) n');
    expect($overlap)->toBeLessThan(1.0)->and($gap)->toBeLessThan(1.0);
    expect(Audit::where('event', 'boundary_updated')->count())->toBe(2);
});

it('keeps uploaded boundaries and only re-traces with --replace', function () {
    lotsAcrossAStreet($this->lgu, $this->west, $this->east);
    DB::update("update barangays set boundary = ST_Multi(ST_Buffer(ST_SetSRID(ST_MakePoint(121.03, 14.60), 4326), 0.0005)), boundary_source = 'uploaded' where id = ?", [$this->west->id]);
    $uploaded = DB::scalar('select ST_AsText(boundary) from barangays where id = ?', [$this->west->id]);

    $this->artisan('barangays:trace-outlines')->expectsOutputToContain('Batis has an official or edited boundary, which is kept')->assertSuccessful();
    $this->artisan('barangays:trace-outlines')->expectsOutputToContain('Tibagan already has a traced outline')->assertSuccessful();
    $this->artisan('barangays:trace-outlines', ['--replace' => true])->expectsOutputToContain('1 barangay outlines traced')->assertSuccessful();

    expect(DB::scalar('select ST_AsText(boundary) from barangays where id = ?', [$this->west->id]))->toBe($uploaded)
        ->and(DB::table('barangays')->where('id', $this->east->id)->value('boundary_source'))->toBe('traced');
});

it('changes nothing on a dry run', function () {
    lotsAcrossAStreet($this->lgu, $this->west, $this->east);

    $this->artisan('barangays:trace-outlines', ['--dry-run' => true])->expectsOutputToContain('DRY RUN')->assertSuccessful();

    expect(DB::table('barangays')->whereNotNull('boundary')->count())->toBe(0);
});

it('serves the city outline and says while it is provisional', function () {
    $viewer = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $viewer->setLguRole(Role::Viewer);

    $this->actingAs($viewer)->getJson('/api/barangays/outline')
        ->assertOk()->assertJsonPath('geometry', null)->assertJsonPath('properties.barangays', 0);

    lotsAcrossAStreet($this->lgu, $this->west, $this->east);
    $this->artisan('barangays:trace-outlines')->assertSuccessful();

    $this->actingAs($viewer)->getJson('/api/barangays/outline')
        ->assertOk()
        ->assertJsonPath('type', 'Feature')
        ->assertJsonPath('geometry.type', 'MultiPolygon')
        ->assertJsonCount(1, 'geometry.coordinates')          // one city, no sliver holes
        ->assertJsonCount(1, 'geometry.coordinates.0')
        ->assertJsonPath('properties.barangays', 2)
        ->assertJsonPath('properties.provisional', true)
        ->assertJsonPath('properties.name', $this->lgu->name);
    $this->actingAs($viewer)->getJson('/api/barangays/boundaries')
        ->assertJsonPath('features.0.properties.provisional', true);

    DB::table('barangays')->whereNotNull('boundary')->update(['boundary_source' => 'uploaded']);
    $this->actingAs($viewer)->getJson('/api/barangays/outline')->assertJsonPath('properties.provisional', false);
});

<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\ParcelExport;
use App\Models\User;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/*
 * Parcel exports (plan Day 46). Runs the real ogr2ogr of the app image, with the queue running
 * jobs inline.
 */

beforeEach(function () {
    Storage::fake('s3');
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $barangays = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->orderBy('name')->get();
    $this->greenhills = $barangays->firstWhere('name', 'Greenhills');
    $this->other = $barangays->firstWhere('name', '!=', 'Greenhills');
    $owner = Owner::factory()->create(['lgu_id' => $this->lgu->id, 'name' => 'María Dela Peña']);
    $this->parcels = collect([
        Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-001', 'lot_no' => '0450', 'owner_id' => $owner->id, 'tax_status' => 'delinquent']),
        Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => null, 'classification' => null]),
        Parcel::factory()->withoutGeometry()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-003']),
        Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->other->id, 'pin' => '116-02-001-01-001']),
    ]);
    foreach (['mapper' => Role::TaxMapper, 'assessor' => Role::Assessor] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
});

afterEach(fn () => RowLevelSecurity::reset());

/** Starts an export and returns it once the (inline) job has run. */
function runExport($test, User $user, string $format, array $filters = []): array
{
    $started = $test->actingAs($user)->postJson('/api/exports', ['format' => $format, 'filters' => $filters])->assertStatus(202)->json('data');

    return $test->actingAs($user)->getJson("/api/exports/{$started['id']}")->assertOk()->json('data');
}

/** Downloads an export to a temporary file, for GDAL to read back. */
function downloadExport($test, User $user, array $export): string
{
    $response = $test->actingAs($user)->get("/api/exports/{$export['id']}/download")->assertOk();
    expect($response->headers->get('content-disposition'))->toContain($export['file_name']);
    $path = sys_get_temp_dir().'/'.uniqid('exp-').'-'.$export['file_name'];
    file_put_contents($path, $response->streamedContent());

    return $path;
}

/** Features GDAL reads back from a file: [properties, geometry type]. */
function readBack(string $path): array
{
    $json = Process::run(['ogr2ogr', '-f', 'GeoJSON', '/vsistdout/', $path])->throw()->output();

    return array_map(fn ($f) => [$f['properties'], $f['geometry']['type'] ?? null], json_decode($json, true)['features']);
}

it('exports the filtered parcel list as GeoJSON, with the same filters as the Parcels page', function () {
    $export = runExport($this, $this->mapper, 'geojson', ['barangay_id' => $this->greenhills->id, 'has_geometry' => 'true']);
    expect($export)->toMatchArray(['status' => 'ready', 'row_count' => 2, 'error' => null])
        ->and($export['file_name'])->toMatch('/^san-juan-parcels-\d{8}-\d{4}\.geojson$/');

    $features = readBack(downloadExport($this, $this->mapper, $export));
    expect($features)->toHaveCount(2)
        ->and(array_column($features, 1))->toBe(['MultiPolygon', 'MultiPolygon']);
    $first = collect($features)->firstWhere('0.PIN', '116-02-021-01-001')[0];
    expect($first)->toMatchArray(['BARANGAY' => 'Greenhills', 'LOT_NO' => '0450', 'OWNER' => 'María Dela Peña', 'CLASS' => 'R', 'ASSESS' => 'Unassessed'])
        ->and($first['AREA_M2'])->toEqualWithDelta(500, 5)
        ->and($first)->not->toHaveKey('TAX_STATUS'); // Tax Mappers do not see tax status
});

it('zips a Shapefile with its projection and UTF-8 encoding, and writes KML, CSV and Excel', function () {
    $shp = runExport($this, $this->mapper, 'shapefile');
    expect($shp['row_count'])->toBe(4);
    $zipPath = downloadExport($this, $this->mapper, $shp);
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->sort()->values()->all();
    expect($names)->toBe(['parcels.cpg', 'parcels.dbf', 'parcels.prj', 'parcels.shp', 'parcels.shx']);
    $features = readBack('/vsizip/'.$zipPath.'/parcels.shp');
    expect($features)->toHaveCount(4)
        ->and(collect($features)->firstWhere('0.PIN', '116-02-021-01-001')[0]['OWNER'])->toBe('María Dela Peña')
        ->and(collect($features)->firstWhere('0.PIN', '116-02-021-01-003')[1])->toBeNull(); // no shape yet

    // KML holds shapes only: 116-02-021-01-003 has none yet.
    $kmlExport = runExport($this, $this->mapper, 'kml', ['pin' => '116-02-021']);
    expect($kmlExport['row_count'])->toBe(1)
        ->and(array_column(array_column(readBack(downloadExport($this, $this->mapper, $kmlExport)), 0), 'Name'))->toBe(['116-02-021-01-001']);

    $csv = runExport($this, $this->assessor, 'csv', ['classification' => 'none']);
    $text = $this->actingAs($this->assessor)->get("/api/exports/{$csv['id']}/download")->streamedContent();
    expect($text)->toStartWith("\u{FEFF}PIN,BARANGAY,SECTION,LOT_NO")
        ->and($text)->toContain('TAX_STATUS') // Assessors see tax status
        ->and(substr_count(trim($text), "\n"))->toBe(1);

    $xlsx = readBack(downloadExport($this, $this->assessor, runExport($this, $this->assessor, 'xlsx', ['tax_status' => 'delinquent'])));
    expect($xlsx)->toHaveCount(1)
        ->and($xlsx[0][0])->toMatchArray(['PIN' => '116-02-021-01-001', 'LOT_NO' => '0450', 'TAX_STATUS' => 'Delinquent']);
});

it('says when nothing matches, keeps exports to their owner, and prunes old ones', function () {
    $empty = runExport($this, $this->mapper, 'csv', ['q' => 'no such parcel']);
    expect($empty)->toMatchArray(['status' => 'failed', 'error' => 'No parcels match these filters, so there is nothing to export.']);
    $this->actingAs($this->mapper)->get("/api/exports/{$empty['id']}/download")->assertNotFound();

    // A Tax Mapper cannot ask for tax status: the filter is dropped.
    $export = runExport($this, $this->mapper, 'geojson', ['tax_status' => 'delinquent', 'unknown' => 'x']);
    expect($export['row_count'])->toBe(4)->and((array) $export['filters'])->toBe([]);

    $this->actingAs($this->assessor)->getJson("/api/exports/{$export['id']}")->assertForbidden();
    $this->actingAs($this->assessor)->get("/api/exports/{$export['id']}/download")->assertForbidden();
    $this->actingAs($this->assessor)->getJson('/api/exports')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->mapper)->getJson('/api/exports')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.formats.1', ['key' => 'shapefile', 'label' => 'Shapefile (zip)']);
    $this->actingAs($this->mapper)->postJson('/api/exports', ['format' => 'pdf'])->assertUnprocessable()->assertJsonValidationErrors('format');

    $path = ParcelExport::findOrFail($export['id'])->path;
    Storage::disk('s3')->assertExists($path);
    ParcelExport::whereKey($export['id'])->update(['created_at' => now()->subDays(8)]);
    $this->artisan('exports:prune')->expectsOutput('Removed 1 old exports.')->assertSuccessful();
    Storage::disk('s3')->assertMissing($path);
    expect(ParcelExport::count())->toBe(1);

    $this->actingAs($this->mapper)->deleteJson("/api/exports/{$empty['id']}")->assertNoContent();
});

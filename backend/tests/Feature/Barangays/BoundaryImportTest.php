<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\BoundaryImport;
use App\Models\Lgu;
use App\Models\User;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use OwenIt\Auditing\Models\Audit;

/*
 * Plan Day 14. Runs the real ogr2ogr from the app image, with the queue running jobs inline.
 */

beforeEach(function () {
    Storage::fake('s3');
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->admin = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->admin->setLguRole(Role::SystemAdmin);
    Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->update(['psgc_code' => '1381400021']);
});

afterEach(fn () => RowLevelSecurity::reset());

/** A small square near San Juan, as a GeoJSON polygon ring. */
function square(float $lng, float $lat, float $size = 0.002): array
{
    return [[[$lng, $lat], [$lng + $size, $lat], [$lng + $size, $lat + $size], [$lng, $lat + $size], [$lng, $lat]]];
}

/** Three shapes: one matched by code, one by name (with a "Brgy." prefix), one unknown, plus a point. */
function boundaryGeoJson(): string
{
    $feature = fn (array $props, array $geometry) => ['type' => 'Feature', 'properties' => $props, 'geometry' => $geometry];

    return json_encode(['type' => 'FeatureCollection', 'features' => [
        $feature(['ADM4_PCODE' => 'PH1381400021', 'ADM4_EN' => 'Greenhills'], ['type' => 'Polygon', 'coordinates' => square(121.045, 14.600)]),
        $feature(['BRGY_NAME' => 'Brgy. Addition Hills'], ['type' => 'Polygon', 'coordinates' => square(121.030, 14.590)]),
        $feature(['BRGY_NAME' => 'Nowhere'], ['type' => 'Polygon', 'coordinates' => square(121.020, 14.580)]),
        $feature(['BRGY_NAME' => 'A point'], ['type' => 'Point', 'coordinates' => [121.03, 14.6]]),
    ]]);
}

function uploadBoundaries($test, UploadedFile $file, array $extra = []): array
{
    return $test->actingAs($test->admin)
        ->post('/api/boundary-imports', ['file' => $file, ...$extra], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data');
}

it('stages a GeoJSON upload and suggests matches by code and by name', function () {
    $import = uploadBoundaries($this, UploadedFile::fake()->createWithContent('brgy.geojson', boundaryGeoJson()));

    $data = $this->actingAs($this->admin)->getJson("/api/boundary-imports/{$import['id']}")
        ->assertOk()
        ->assertJsonPath('data.status', 'ready')
        ->assertJsonPath('data.feature_count', 3)
        ->assertJsonPath('data.skipped_count', 1)
        ->assertJsonPath('data.matched_count', 2)
        ->json('data');

    $byLabel = collect($data['features'])->keyBy('label');
    $greenhills = Barangay::where('name', 'Greenhills')->value('id');
    $addition = Barangay::where('name', 'Addition Hills')->value('id');
    expect($byLabel['Greenhills']['barangay_id'])->toBe($greenhills)
        ->and($byLabel['Greenhills']['match_method'])->toBe('code')
        ->and($byLabel['Brgy. Addition Hills']['barangay_id'])->toBe($addition)
        ->and($byLabel['Brgy. Addition Hills']['match_method'])->toBe('name')
        ->and($byLabel['Nowhere']['barangay_id'])->toBeNull()
        ->and($byLabel['Greenhills']['geometry']['type'])->toBe('MultiPolygon')
        ->and($byLabel['Greenhills']['area_hectares'])->toBeGreaterThan(4.0);
});

/** Zips the test shapes as a Shapefile, in PRS92 Zone III (EPSG:3123) like many LGU files. */
function shapefileZip(bool $withPrj = true): UploadedFile
{
    $dir = sys_get_temp_dir().'/shp'.uniqid();
    mkdir($dir);
    file_put_contents("{$dir}/in.geojson", boundaryGeoJson());
    Process::run(['ogr2ogr', '-f', 'ESRI Shapefile', "{$dir}/brgy.shp", "{$dir}/in.geojson",
        '-t_srs', 'EPSG:3123', '-where', "BRGY_NAME <> 'A point' OR BRGY_NAME IS NULL", '-nlt', 'POLYGON'])->throw();
    $zip = new ZipArchive;
    $zip->open("{$dir}/brgy.zip", ZipArchive::CREATE);
    foreach ($withPrj ? ['shp', 'shx', 'dbf', 'prj'] : ['shp', 'shx', 'dbf'] as $ext) {
        $zip->addFile("{$dir}/brgy.{$ext}", "brgy.{$ext}");
    }
    $zip->close();

    return new UploadedFile("{$dir}/brgy.zip", 'boundaries.zip', 'application/zip', null, true);
}

it('reads a zipped Shapefile and reprojects it to WGS 84', function () {
    $import = uploadBoundaries($this, shapefileZip());

    expect(BoundaryImport::find($import['id']))
        ->error->toBeNull()
        ->status->toBe('ready')
        ->feature_count->toBe(3);

    // Back in longitude/latitude, where the shapes were drawn.
    $centre = DB::selectOne('select ST_X(ST_Centroid(ST_Collect(geom))) as x, ST_Y(ST_Centroid(ST_Collect(geom))) as y from boundary_import_features');
    expect($centre->x)->toBeGreaterThan(121.0)->toBeLessThan(121.1)
        ->and($centre->y)->toBeGreaterThan(14.5)->toBeLessThan(14.7);
});

it('asks for the coordinate system when a Shapefile has no .prj', function () {
    $import = uploadBoundaries($this, shapefileZip(withPrj: false));
    expect(BoundaryImport::find($import['id'])->error)->toContain('no coordinate system');

    $import = uploadBoundaries($this, shapefileZip(withPrj: false), ['source_srs' => 'EPSG:3123']);
    expect(BoundaryImport::find($import['id']))->status->toBe('ready');
});

it('explains why a file could not be read', function (string $name, string $content, string $message) {
    $import = uploadBoundaries($this, UploadedFile::fake()->createWithContent($name, $content));

    $this->actingAs($this->admin)->getJson("/api/boundary-imports/{$import['id']}")
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error', fn ($e) => str_contains($e, $message));
})->with([
    'not geodata' => ['brgy.geojson', 'this is not json', 'could not be read as map data'],
    'no polygons' => ['brgy.geojson', json_encode(['type' => 'FeatureCollection', 'features' => [
        ['type' => 'Feature', 'properties' => ['n' => 'p'], 'geometry' => ['type' => 'Point', 'coordinates' => [121, 14]]],
    ]]), 'has no polygons'],
    'zip without a shapefile' => ['brgy.zip', (function () {
        $path = tempnam(sys_get_temp_dir(), 'z');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', 'hi');
        $zip->close();

        return (string) file_get_contents($path);
    })(), 'no .shp or .geojson'],
]);

it('rejects other file types at upload', function () {
    $this->actingAs($this->admin)
        ->post('/api/boundary-imports', ['file' => UploadedFile::fake()->create('brgy.kml', 5)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
});

it('lets the admin fix matches, refuses to use a barangay twice, and saves boundaries with an audit entry', function () {
    $import = uploadBoundaries($this, UploadedFile::fake()->createWithContent('brgy.geojson', boundaryGeoJson()));
    $features = collect($this->actingAs($this->admin)->getJson("/api/boundary-imports/{$import['id']}")->json('data.features'))->keyBy('label');
    $greenhills = Barangay::where('name', 'Greenhills')->value('id');
    $isabelita = Barangay::where('name', 'Isabelita')->value('id');

    // Greenhills is already taken by the first shape.
    $this->actingAs($this->admin)->putJson("/api/boundary-imports/{$import['id']}/matches", ['matches' => [
        ['feature_id' => $features['Nowhere']['id'], 'barangay_id' => $greenhills],
    ]])->assertUnprocessable();

    $this->actingAs($this->admin)->putJson("/api/boundary-imports/{$import['id']}/matches", ['matches' => [
        ['feature_id' => $features['Nowhere']['id'], 'barangay_id' => $isabelita],
    ]])->assertOk()->assertJsonPath('data.matched_count', 3);

    // Greenhills had a traced outline: the upload replaces it, and it is kept as an earlier version.
    DB::update("update barangays set boundary = ST_Multi(ST_GeomFromText('POLYGON((121.05 14.60, 121.051 14.60, 121.051 14.601, 121.05 14.601, 121.05 14.60))', 4326)), boundary_source = 'traced' where id = ?", [$greenhills]);
    $this->actingAs($this->admin)->postJson("/api/boundary-imports/{$import['id']}/save")
        ->assertOk()->assertJsonPath('data.saved_count', 3)->assertJsonPath('data.status', 'saved');
    expect(DB::table('barangay_boundary_versions')->get(['barangay_id', 'boundary_source', 'replaced_how', 'reason'])->map(fn ($v) => (array) $v)->all())
        ->toBe([['barangay_id' => $greenhills, 'boundary_source' => 'traced', 'replaced_how' => 'uploaded', 'reason' => 'brgy.geojson']]);

    expect(Barangay::whereNotNull('boundary')->pluck('name')->sort()->values()->all())
        ->toBe(['Addition Hills', 'Greenhills', 'Isabelita'])
        ->and(Barangay::whereNotNull('boundary')->pluck('boundary_source')->unique()->all())->toBe(['uploaded'])
        ->and(Audit::where('event', 'boundary_updated')->where('lgu_id', $this->lgu->id)->count())->toBe(3);

    // Saved uploads can't be changed again.
    $this->actingAs($this->admin)->postJson("/api/boundary-imports/{$import['id']}/save")->assertUnprocessable();
    $this->actingAs($this->admin)->getJson('/api/barangays')->assertJsonPath('data.0.has_boundary', true);
});

it('stores staged shapes under the uploading LGU only', function () {
    uploadBoundaries($this, UploadedFile::fake()->createWithContent('brgy.geojson', boundaryGeoJson()));

    expect(DB::table('boundary_import_features')->distinct()->pluck('lgu_id')->all())->toBe([$this->lgu->id]);
});

it('keeps boundary uploads to System Admins', function () {
    $viewer = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $viewer->setLguRole(Role::Viewer);

    $this->actingAs($viewer)->getJson('/api/boundary-imports')->assertForbidden();
    $this->actingAs($viewer)
        ->post('/api/boundary-imports', ['file' => UploadedFile::fake()->createWithContent('b.geojson', boundaryGeoJson())], ['Accept' => 'application/json'])
        ->assertForbidden();
});

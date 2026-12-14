<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\ParcelImport;
use App\Models\User;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/*
 * Data imports (plan Week 8). Runs the real GDAL tools of the app image, with the queue
 * running jobs inline.
 */

beforeEach(function () {
    Storage::fake('s3');
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->lgu->forceFill(['config' => ['pin_format' => [
        'separator' => '-',
        'segments' => [['key' => 'province', 'length' => 3], ['key' => 'municipality', 'length' => 2], ['key' => 'barangay', 'length' => 3], ['key' => 'section', 'length' => 2], ['key' => 'parcel', 'length' => 3]],
        'codes' => ['province' => '116', 'municipality' => '02'],
    ]]])->save();
    $this->greenhills = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    $this->greenhills->forceFill(['pin_codes' => ['barangay' => '021']])->save();
    // Greenhills: a 400 m square from 121.0500, 14.6000.
    DB::update('update barangays set boundary = ST_Multi(ST_GeomFromGeoJSON(?)) where id = ?',
        [json_encode(importSquare(121.05, 14.6, 400) + ['crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:4326']]]), $this->greenhills->id]);
    foreach (['mapper' => Role::TaxMapper, 'encoder' => Role::Encoder] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
});

afterEach(fn () => RowLevelSecurity::reset());

/** A square of the given size in metres, south-west corner at lng, lat. */
function importSquare(float $lng, float $lat, float $metres): array
{
    $dLat = $metres / 111320;
    $dLng = $metres / (111320 * cos(deg2rad($lat)));

    return ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + $dLng, $lat], [$lng + $dLng, $lat + $dLat], [$lng, $lat + $dLat], [$lng, $lat]]]];
}

/** The lot at (column, row) of a 20 m grid inside Greenhills. */
function importLot(int $col, int $row = 0): array
{
    return importSquare(121.0502 + $col * 0.0002, 14.6002 + $row * 0.0002, 20);
}

/** @param list<array{0: array<string, mixed>, 1: array<string, mixed>|null}> $features */
function importGeoJson(array $features): string
{
    return json_encode(['type' => 'FeatureCollection', 'features' => array_map(
        fn ($f) => ['type' => 'Feature', 'properties' => $f[0], 'geometry' => $f[1]], $features)]);
}

function uploadImport($test, UploadedFile $file, array $extra = []): array
{
    return $test->actingAs($test->mapper)
        ->post('/api/imports', ['file' => $file, ...$extra], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data');
}

/** Maps columns, checks the rows, and returns the import as it then is. */
function checkImport($test, int $id, array $mapping, array $options = []): array
{
    $test->actingAs($test->mapper)->putJson("/api/imports/{$id}/mapping", ['mapping' => $mapping, ...$options])->assertStatus(202);

    return $test->actingAs($test->mapper)->getJson("/api/imports/{$id}")->assertOk()->assertJsonPath('data.status', 'validated')->json('data');
}

/** @return array<int, array<string, mixed>> rows by row number */
function importRows($test, int $id): array
{
    return collect($test->actingAs($test->mapper)->getJson("/api/imports/{$id}/rows?per_page=100")->assertOk()->json('data'))->keyBy('row_no')->all();
}

/** The given GeoJSON polygon in PRS92 zone 3 (EPSG:3123), as a Shapefile or DXF would hold it. */
function toPrs92(array $polygon): array
{
    return json_decode(DB::scalar('select ST_AsGeoJSON(ST_Transform(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326), 3123), 3)', [json_encode($polygon)]), true);
}

/** Runs ogr2ogr to turn GeoJSON (in EPSG:3123 metres) into another format; returns the file path. */
function convertWithGdal(string $geojson, string $driver, string $extension): string
{
    $dir = sys_get_temp_dir().'/imp-test-'.uniqid();
    mkdir($dir);
    file_put_contents("{$dir}/in.geojson", $geojson);
    Process::run(['ogr2ogr', '-f', $driver, "{$dir}/lots.{$extension}", "{$dir}/in.geojson"])->throw();

    return $dir;
}

it('reads a GeoJSON file, guesses the columns, checks every row and imports it', function () {
    $owner = Owner::factory()->create(['lgu_id' => $this->lgu->id, 'name' => 'Juan dela Cruz']);
    $file = importGeoJson([
        [['PIN' => '116-2-21-1-5', 'LOT_NO' => '12', 'OWNER' => 'JUAN DELA CRUZ', 'CLASS' => 'r', 'AREA' => '400 sqm'], importLot(0)],
        [['PIN' => '116-02-021-01-006', 'LOT_NO' => '13', 'OWNER' => 'Ana Reyes', 'CLASS' => 'Commercial', 'AREA' => '1,000'], importLot(1)],
        [['PIN' => '116-02-021-01-006', 'LOT_NO' => '14', 'OWNER' => '', 'CLASS' => 'Q', 'AREA' => ''], importLot(2)],
        [['PIN' => '12-34', 'LOT_NO' => '15', 'OWNER' => 'Ana Reyes', 'CLASS' => '', 'AREA' => ''], importLot(3)],
        [['PIN' => '', 'LOT_NO' => 'X', 'OWNER' => '', 'CLASS' => '', 'AREA' => ''], importSquare(121.10, 14.65, 20)],
        [['PIN' => '', 'LOT_NO' => 'P', 'OWNER' => '', 'CLASS' => '', 'AREA' => ''], ['type' => 'Point', 'coordinates' => [121.051, 14.601]]],
    ]);

    $import = uploadImport($this, UploadedFile::fake()->createWithContent('lots.geojson', $file));
    expect($import['kind'])->toBe('parcels')->and($import['format'])->toBe('geojson');

    $read = $this->actingAs($this->mapper)->getJson("/api/imports/{$import['id']}")->assertOk()
        ->assertJsonPath('data.status', 'mapping')->assertJsonPath('data.row_count', 6)->json('data');
    expect((array) $read['mapping'])->toEqual(['pin' => 'PIN', 'lot_no' => 'LOT_NO', 'owner' => 'OWNER', 'classification' => 'CLASS', 'titled_area' => 'AREA'])
        ->and(collect($read['columns'])->firstWhere('name', 'PIN')['samples'])->toBe(['116-2-21-1-5', '116-02-021-01-006', '12-34']);

    $checked = checkImport($this, $import['id'], (array) $read['mapping']);
    expect($checked['counts'])->toMatchArray(['rows' => 6, 'create' => 4, 'error' => 2]);

    $rows = importRows($this, $import['id']);
    expect($rows[1]['values'])->toMatchArray(['pin' => '116-02-021-01-005', 'section' => 1, 'barangay' => 'Greenhills', 'classification' => 'R', 'titled_area_sqm' => 400])
        ->and($rows[1]['level'])->toBe('ok')
        ->and($rows[2]['level'])->toBe('warning') // mapped 400 m², titled 1,000 m²
        ->and($rows[2]['values']['classification'])->toBe('C')
        ->and($rows[3]['values'])->not->toHaveKey('pin')
        ->and(collect($rows[3]['messages'])->pluck('text')->join(' '))->toContain('Row 2 of this file has the same PIN')
        ->and(collect($rows[3]['messages'])->pluck('text')->join(' '))->toContain('class "Q" is not one of your classification codes')
        ->and(collect($rows[4]['messages'])->pluck('text')->join(' '))->toContain('does not fit your PIN format')
        ->and($rows[5]['level'])->toBe('error')
        ->and($rows[5]['messages'][0]['text'])->toContain('outside every barangay')
        ->and($rows[6]['messages'][0]['text'])->toBe('Not a closed shape (Point), so not a parcel.');

    $this->actingAs($this->mapper)->getJson("/api/imports/{$import['id']}/map")->assertOk()->assertJsonCount(5, 'features');
    $report = $this->actingAs($this->mapper)->get("/api/imports/{$import['id']}/report")->assertOk()->streamedContent();
    expect($report)->toContain('Row,Layer,Result')->toContain('outside every barangay');

    $this->actingAs($this->mapper)->postJson("/api/imports/{$import['id']}/commit")->assertStatus(202);
    $done = $this->actingAs($this->mapper)->getJson("/api/imports/{$import['id']}")->assertOk()
        ->assertJsonPath('data.status', 'committed')->json('data');
    expect($done['counts'])->toMatchArray(['created' => 4, 'owners_created' => 1]);

    $parcels = Parcel::where('source_ref', 'like', "import:{$import['id']}:%")->orderBy('source_ref')->get();
    expect($parcels)->toHaveCount(4)
        ->and($parcels->firstWhere('lot_no', '12'))->pin->toBe('116-02-021-01-005')->owner_id->toBe($owner->id)->assessment_status->toBe('draft')
        ->and($parcels->firstWhere('lot_no', '15')->pin)->toBeNull()
        ->and($parcels->firstWhere('lot_no', '13')->owner->name)->toBe('Ana Reyes')
        ->and($parcels->firstWhere('lot_no', '15')->owner->name)->toBe('Ana Reyes')
        ->and($parcels->firstWhere('lot_no', '12')->area_sqm)->toEqualWithDelta(400, 5);
    $this->actingAs($this->mapper)->getJson("/api/parcels?filter[import]={$import['id']}")->assertOk()->assertJsonCount(4, 'data');
    // Recorded in the change history under the person who started the import.
    expect(DB::table('audits')->where('auditable_type', (new Parcel)->getMorphClass())->whereIn('auditable_id', $parcels->pluck('id'))
        ->where('event', 'created')->pluck('user_id')->unique()->all())->toBe([$this->mapper->id]);

    // A second run of the same file finds the parcels already on the map.
    $again = uploadImport($this, UploadedFile::fake()->createWithContent('lots.geojson', $file));
    $checked = checkImport($this, $again['id'], (array) $read['mapping']);
    expect($checked['counts'])->toMatchArray(['create' => 0]);
    $rows = importRows($this, $again['id']);
    expect($rows[1]['messages'][0]['text'])->toBe('PIN 116-02-021-01-005 is already on the map, so this row is skipped.')
        ->and(collect($rows[4]['messages'])->pluck('text')->join(' '))->toContain('already on the map as');
    $this->actingAs($this->mapper)->postJson("/api/imports/{$again['id']}/commit")->assertUnprocessable();
});

it('reprojects a Shapefile in PRS92, asking for the coordinate system when there is no .prj', function () {
    $geojson = importGeoJson([[['PIN' => '116-02-021-02-001'], toPrs92(importLot(0, 2))], [['PIN' => '116-02-021-02-002'], toPrs92(importLot(1, 2))]]);
    $dir = convertWithGdal($geojson, 'ESRI Shapefile', 'shp');
    $zip = new ZipArchive;
    $zip->open("{$dir}/lots.zip", ZipArchive::CREATE);
    foreach (['shp', 'shx', 'dbf'] as $part) { // no .prj
        $zip->addFile("{$dir}/lots.{$part}", "lots.{$part}");
    }
    $zip->close();

    $failed = uploadImport($this, new UploadedFile("{$dir}/lots.zip", 'lots.zip', null, null, true));
    $this->actingAs($this->mapper)->getJson("/api/imports/{$failed['id']}")
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error', fn ($e) => str_contains($e, 'does not say which coordinate system') && str_contains($e, 'no .prj'));

    $import = uploadImport($this, new UploadedFile("{$dir}/lots.zip", 'lots.zip', null, null, true), ['source_srs' => 'EPSG:3123']);
    $checked = checkImport($this, $import['id'], ['pin' => 'PIN']);
    expect($checked['counts'])->toMatchArray(['ok' => 2, 'create' => 2])
        ->and($checked['detected_srs'])->toBe('EPSG:3123');
    $rows = importRows($this, $import['id']);
    expect($rows[1]['area_sqm'])->toEqualWithDelta(400, 5)
        ->and($rows[1]['values'])->toMatchArray(['barangay' => 'Greenhills', 'section' => 2]);
});

it('builds parcels from closed CAD lines in the chosen layers, with the lot number written inside', function () {
    $lot = fn (int $col) => toPrs92(importLot($col))['coordinates'][0];
    $centre = fn (int $col) => DB::selectOne('select ST_X(p) as x, ST_Y(p) as y from (select ST_Centroid(ST_GeomFromGeoJSON(?)) as p) s', [json_encode(toPrs92(importLot($col)))]);
    $c0 = $centre(0);
    $c1 = $centre(1);
    $geojson = importGeoJson([
        [['Layer' => 'LOTS'], ['type' => 'LineString', 'coordinates' => $lot(0)]],
        [['Layer' => 'LOTS'], ['type' => 'Polygon', 'coordinates' => [$lot(0)]]], // its hatch
        [['Layer' => 'LOTS'], ['type' => 'LineString', 'coordinates' => $lot(1)]],
        [['Layer' => 'LOTS'], ['type' => 'LineString', 'coordinates' => array_slice($lot(2), 0, 3)]], // not closed
        [['Layer' => 'ROADS'], ['type' => 'LineString', 'coordinates' => $lot(3)]],
        [['Layer' => 'TEXT', 'OGR_STYLE' => 'LABEL(f:"Arial",t:"LOT 7",s:1g)'], ['type' => 'Point', 'coordinates' => [$c0->x, $c0->y]]],
        [['Layer' => 'TEXT', 'OGR_STYLE' => 'LABEL(f:"Arial",t:"LOT 8",s:1g)'], ['type' => 'Point', 'coordinates' => [$c1->x, $c1->y]]],
    ]);
    $dir = convertWithGdal($geojson, 'DXF', 'dxf');

    $import = uploadImport($this, new UploadedFile("{$dir}/lots.dxf", 'tax map.dxf', null, null, true), ['source_srs' => 'EPSG:3123']);
    $read = $this->actingAs($this->mapper)->getJson("/api/imports/{$import['id']}")->assertJsonPath('data.status', 'mapping')->json('data');
    expect(collect($read['layers'])->keyBy('name')->map(fn ($l) => [$l['rows'], $l['shapes']])->all())
        ->toBe(['LOTS' => [4, 3], 'TEXT' => [2, 0], 'ROADS' => [1, 1]])
        ->and((array) $read['mapping'])->toBe(['lot_no' => 'Label inside']);

    $checked = checkImport($this, $import['id'], ['lot_no' => 'Label inside'], ['layers' => ['LOTS']]);
    expect($checked['counts'])->toMatchArray(['create' => 2, 'excluded' => 3, 'skipped' => 2]);
    $rows = importRows($this, $import['id']);
    expect($rows[1]['values']['lot_no'])->toBe('LOT 7')
        ->and($rows[2]['messages'][0]['text'])->toBe('The same shape as row 1, which is imported instead.')
        ->and($rows[3]['values']['lot_no'])->toBe('LOT 8')
        ->and($rows[4]['messages'][0]['text'])->toBe('Not a closed shape (Linestring), so not a parcel.');
});

it('updates parcels on the map from a spreadsheet, matched by PIN or lot no.', function () {
    $a = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-001', 'lot_no' => '1', 'title_no' => 'T-1']);
    $b = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-002', 'lot_no' => '2', 'title_no' => 'T-2']);
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-003', 'lot_no' => '2']);
    $csv = "PIN,Title No,Owner Name,Lot\n116-02-021-01-001,TCT-555,Maria Santos,1\n1160202101002,T-2,,2\n116-02-021-09-999,X,,9\n";

    $import = uploadImport($this, UploadedFile::fake()->createWithContent('owners.csv', $csv));
    expect($import['kind'])->toBe('attributes');
    $read = $this->actingAs($this->mapper)->getJson("/api/imports/{$import['id']}")->json('data');
    expect((array) $read['mapping'])->toEqual(['pin' => 'PIN', 'lot_no' => 'Lot', 'title_no' => 'Title No', 'owner' => 'Owner Name']);

    $checked = checkImport($this, $import['id'], ['pin' => 'PIN', 'title_no' => 'Title No', 'owner' => 'Owner Name']);
    expect($checked['counts'])->toMatchArray(['update' => 1, 'skipped' => 1, 'error' => 1]);
    $rows = importRows($this, $import['id']);
    expect((array) $rows[1]['values']['changes'])->toEqual(['title_no' => ['T-1', 'TCT-555'], 'owner' => [null, 'Maria Santos']])
        ->and($rows[2]['messages'][0]['text'])->toBe('Nothing to change: the parcel already has these details.')
        ->and($rows[3]['messages'][0]['text'])->toBe('No parcel on the map has PIN 116-02-021-09-999.');

    $this->actingAs($this->mapper)->postJson("/api/imports/{$import['id']}/commit")->assertStatus(202);
    expect($a->fresh())->title_no->toBe('TCT-555')->version->toBe(2)
        ->and($a->fresh()->owner->name)->toBe('Maria Santos')
        ->and($b->fresh()->version)->toBe(1);

    // By lot no., a lot shared by two parcels needs a barangay column.
    $byLot = uploadImport($this, UploadedFile::fake()->createWithContent('lots.csv', "Lot,Remarks\n2,Checked\n"));
    $this->actingAs($this->mapper)->putJson("/api/imports/{$byLot['id']}/mapping", ['mapping' => ['remarks' => 'Remarks'], 'match_by' => 'lot_no'])
        ->assertUnprocessable()->assertJsonValidationErrors('mapping');
    checkImport($this, $byLot['id'], ['lot_no' => 'Lot', 'remarks' => 'Remarks'], ['match_by' => 'lot_no']);
    expect(importRows($this, $byLot['id'])[1]['messages'][0]['text'])->toBe('2 parcels have lot no. 2. Add a barangay column, or match by PIN.');
});

it('reads Excel workbooks, every cell as text', function () {
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-001', 'survey_no' => null]);
    $dir = sys_get_temp_dir().'/imp-xlsx-'.uniqid();
    mkdir($dir);
    file_put_contents("{$dir}/roll.csv", "PIN No.,Survey,Area\n116-02-021-01-001,Psd-00-012345,0450\n");
    Process::run(['ogr2ogr', '-f', 'XLSX', "{$dir}/roll.xlsx", "{$dir}/roll.csv", '-nln', 'Assessment roll'])->throw();

    $import = uploadImport($this, new UploadedFile("{$dir}/roll.xlsx", 'roll.xlsx', null, null, true));
    $read = $this->actingAs($this->mapper)->getJson("/api/imports/{$import['id']}")->assertJsonPath('data.status', 'mapping')->json('data');
    expect($read['layers'][0]['name'])->toBe('Assessment roll')
        ->and((array) $read['mapping'])->toEqual(['pin' => 'PIN No.', 'survey_no' => 'Survey', 'titled_area' => 'Area'])
        ->and(collect($read['columns'])->firstWhere('name', 'Area')['samples'])->toBe(['0450']);

    checkImport($this, $import['id'], (array) $read['mapping']);
    expect((array) importRows($this, $import['id'])[1]['values']['changes'])
        ->toEqual(['survey_no' => [null, 'Psd-00-012345'], 'titled_area_sqm' => [null, 450]]);
});

it('replaces the shapes of parcels already on the map when asked, keeping the old ones', function () {
    $parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-001',
        'geom' => ParcelFactory::rectangle(121.0502, 14.6002)])->refresh();
    $file = importGeoJson([[['PIN' => '116-02-021-01-001', 'BLK' => '4'], importLot(5, 5)]]);

    $import = uploadImport($this, UploadedFile::fake()->createWithContent('fix.geojson', $file));
    $checked = checkImport($this, $import['id'], ['pin' => 'PIN', 'block_no' => 'BLK'], ['existing' => 'update']);
    expect($checked['counts'])->toMatchArray(['update' => 1, 'create' => 0]);
    expect(importRows($this, $import['id'])[1]['messages'][0]['text'])->toBe('PIN 116-02-021-01-001 is already on the map: its shape and details will be updated.');

    $this->actingAs($this->mapper)->postJson("/api/imports/{$import['id']}/commit")->assertStatus(202);
    $fresh = $parcel->fresh();
    expect($fresh)->block_no->toBe('4')->version->toBe($parcel->version + 1)
        ->and($fresh->area_sqm)->toEqualWithDelta(400, 5)
        ->and(DB::table('parcel_geometry_versions')->where('parcel_id', $parcel->id)->count())->toBe(1);
});

it('keeps imports to System Admins and Tax Mappers, and to their own LGU', function () {
    $file = UploadedFile::fake()->createWithContent('lots.geojson', importGeoJson([[['PIN' => ''], importLot(0)]]));
    $this->actingAs($this->encoder)->post('/api/imports', ['file' => $file], ['Accept' => 'application/json'])->assertForbidden();
    $this->actingAs($this->mapper)->post('/api/imports', ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'hi')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    $import = uploadImport($this, $file);
    $this->actingAs($this->encoder)->getJson("/api/imports/{$import['id']}")->assertForbidden();
    $this->actingAs($this->mapper)->postJson("/api/imports/{$import['id']}/commit")->assertUnprocessable(); // not checked yet
    $this->actingAs($this->mapper)->getJson('/api/imports')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.source_srs.3.code', 'EPSG:3123');

    $path = ParcelImport::findOrFail($import['id'])->path;
    Storage::disk('s3')->assertExists($path);
    $this->actingAs($this->mapper)->deleteJson("/api/imports/{$import['id']}")->assertNoContent();
    Storage::disk('s3')->assertMissing($path);
    expect(DB::table('parcel_import_rows')->count())->toBe(0);
});

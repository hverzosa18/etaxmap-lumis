<?php

use App\Enums\Role;
use App\Models\Lgu;
use App\Models\MapScan;
use App\Models\User;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/*
 * Cadastral scans and outside map layers (plan Day 48). Runs the real GDAL tools of the app
 * image, with the queue running jobs inline.
 */

beforeEach(function () {
    Storage::fake('s3');
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    foreach (['mapper' => Role::TaxMapper, 'viewer' => Role::Viewer] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $this->dir = sys_get_temp_dir().'/scan-test-'.uniqid();
    mkdir($this->dir);
});

afterEach(fn () => RowLevelSecurity::reset());

/** A 400 × 300 pixel image of a 200 × 150 m area of San Juan, in PRS92 zone 3. */
function makeScan(string $dir, string $name, bool $withSrs = true): string
{
    $args = ['gdal_create', '-of', 'GTiff', '-outsize', '400', '300', '-bands', '3', '-burn', '200', '-burn', '120', '-burn', '60',
        '-a_ullr', '501000', '1616000', '501200', '1615850'];
    if ($withSrs) {
        array_push($args, '-a_srs', 'EPSG:3123');
    }
    Process::run([...$args, "{$dir}/{$name}"])->throw();

    return "{$dir}/{$name}";
}

it('cuts a GeoTIFF into tiles in object storage and serves them to the map', function () {
    $file = makeScan($this->dir, 'sheet.tif');
    $scan = $this->actingAs($this->mapper)->post('/api/scans', ['file' => new UploadedFile($file, 'Tax map sheet 12.tif', null, null, true)], ['Accept' => 'application/json'])
        ->assertStatus(202)->json('data');

    $ready = $this->actingAs($this->viewer)->getJson("/api/scans/{$scan['id']}")->assertOk()->json('data');
    expect($ready)->toMatchArray(['name' => 'Tax map sheet 12', 'status' => 'ready', 'error' => null, 'min_zoom' => 14, 'max_zoom' => 19])
        ->and($ready['tile_count'])->toBeGreaterThan(5)
        ->and($ready['bounds'][0])->toEqualWithDelta(121.0106, 0.001)
        ->and($ready['bounds'][1])->toEqualWithDelta(14.6102, 0.001)
        ->and($ready['tile_url'])->toBe("/api/scans/{$scan['id']}/tiles/{z}/{x}/{y}.png");

    // The tile under the scan's south-west corner at zoom 18.
    $z = 18;
    $n = 2 ** $z;
    $x = (int) floor(($ready['bounds'][0] + 180) / 360 * $n);
    $lat = deg2rad($ready['bounds'][1]);
    $y = (int) floor((1 - log(tan($lat) + 1 / cos($lat)) / M_PI) / 2 * $n);
    $tile = $this->actingAs($this->viewer)->get("/api/scans/{$scan['id']}/tiles/{$z}/{$x}/{$y}.png")->assertOk();
    expect($tile->headers->get('content-type'))->toBe('image/png')
        ->and(substr($tile->getContent(), 1, 3))->toBe('PNG');
    $this->actingAs($this->viewer)->get("/api/scans/{$scan['id']}/tiles/{$z}/1/1.png")->assertNotFound();

    $this->actingAs($this->viewer)->getJson('/api/scans')->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($this->viewer)->patchJson("/api/scans/{$scan['id']}", ['name' => 'x'])->assertForbidden();
    $this->actingAs($this->mapper)->patchJson("/api/scans/{$scan['id']}", ['name' => 'Sheet 12 (1985)'])->assertOk()->assertJsonPath('data.name', 'Sheet 12 (1985)');

    $prefix = MapScan::findOrFail($scan['id'])->tilePrefix();
    expect(Storage::disk('s3')->allFiles($prefix))->toHaveCount($ready['tile_count']);
    $this->actingAs($this->mapper)->deleteJson("/api/scans/{$scan['id']}")->assertNoContent();
    expect(Storage::disk('s3')->allFiles($prefix))->toBe([]);
});

it('places a JPEG by its world file, asking for the coordinate system', function () {
    $tif = makeScan($this->dir, 'base.tif', withSrs: false);
    Process::run(['gdal_translate', '-q', '-of', 'JPEG', '-co', 'WORLDFILE=YES', $tif, "{$this->dir}/sheet.jpg"])->throw();
    $zip = new ZipArchive;
    $zip->open("{$this->dir}/sheet.zip", ZipArchive::CREATE);
    $zip->addFile("{$this->dir}/sheet.jpg", 'sheet.jpg');
    $zip->addFile("{$this->dir}/sheet.wld", 'sheet.wld');
    $zip->close();
    $upload = fn (array $extra = []) => $this->actingAs($this->mapper)
        ->post('/api/scans', ['file' => new UploadedFile("{$this->dir}/sheet.zip", 'sheet.zip', null, null, true), ...$extra], ['Accept' => 'application/json'])
        ->assertStatus(202)->json('data.id');

    $failed = MapScan::findOrFail($upload());
    expect($failed->status)->toBe('failed')->and($failed->error)->toContain('does not say which coordinate system');

    $scan = MapScan::findOrFail($upload(['source_srs' => 'EPSG:3123']));
    expect($scan->status)->toBe('ready')->and($scan->bounds[0])->toEqualWithDelta(121.0106, 0.001);

    // An image with no world file cannot be placed.
    $bare = new ZipArchive;
    $bare->open("{$this->dir}/bare.zip", ZipArchive::CREATE);
    $bare->addFile("{$this->dir}/sheet.jpg", 'photo.jpg');
    $bare->close();
    $id = $this->actingAs($this->mapper)->post('/api/scans', ['file' => new UploadedFile("{$this->dir}/bare.zip", 'bare.zip', null, null, true)], ['Accept' => 'application/json'])->json('data.id');
    expect(MapScan::findOrFail($id)->error)->toContain('not its world file (for example photo.jgw)');
});

it('keeps uploads to those who import, and lists only the outside layers set up', function () {
    $file = makeScan($this->dir, 'sheet.tif');
    $this->actingAs($this->viewer)->post('/api/scans', ['file' => new UploadedFile($file, 'sheet.tif', null, null, true)], ['Accept' => 'application/json'])->assertForbidden();
    $this->actingAs($this->mapper)->post('/api/scans', ['file' => UploadedFile::fake()->create('sheet.pdf', 10)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    $this->actingAs($this->viewer)->getJson('/api/map/sources')->assertOk()->assertExactJson(['data' => ['satellite' => null, 'roads' => null]]);
    config(['map.roads.url' => 'https://tiles.example.test/roads/{z}/{x}/{y}.png', 'map.roads.attribution' => '© Example']);
    $this->actingAs($this->viewer)->getJson('/api/map/sources')
        ->assertJsonPath('data.roads', ['url' => 'https://tiles.example.test/roads/{z}/{x}/{y}.png', 'attribution' => '© Example', 'max_zoom' => 19]);
});

<?php

use App\Domain\Parcels\FakeParcelGenerator;
use App\Enums\Role;
use App\Http\Controllers\ParcelMapController;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->viewer = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->viewer->setLguRole(Role::Viewer);
});

it('generates 2,000 fake parcels and serves a map view of them as GeoJSON', function () {
    $result = FakeParcelGenerator::run($this->lgu, 2000, [121.05, 14.595]);
    expect($result['parcels'])->toBe(2000)
        ->and(Parcel::withoutGlobalScopes()->where('barangay_id', $result['barangay']->id)->count())->toBe(2000)
        ->and(Parcel::withoutGlobalScopes()->whereNull('area_sqm')->count())->toBe(0);

    $started = microtime(true);
    $map = $this->actingAs($this->viewer)->get('/api/parcels/map?bbox=121.04,14.59,121.07,14.62')
        ->assertOk()->assertHeader('Content-Type', 'application/geo+json');
    $seconds = microtime(true) - $started;

    $json = json_decode($map->getContent(), true);
    expect($json['type'])->toBe('FeatureCollection')
        ->and($json['features'])->toHaveCount(2000)
        ->and($json['truncated'])->toBeFalse()
        ->and($json['features'][0]['geometry']['type'])->toBe('MultiPolygon')
        ->and($json['features'][0]['properties'])->toHaveKeys(['id', 'pin', 'classification', 'assessment_status'])
        ->and($json['features'][0]['properties'])->not->toHaveKey('tax_status')
        ->and($seconds)->toBeLessThan(5.0);

    // Running it again replaces the fake barangay rather than adding another.
    FakeParcelGenerator::run($this->lgu, 50, [121.05, 14.595]);
    expect(Parcel::withoutGlobalScopes()->count())->toBe(50);
});

it('returns only parcels inside the box, and can filter them', function () {
    FakeParcelGenerator::run($this->lgu, 200, [121.05, 14.595]);

    $small = json_decode($this->actingAs($this->viewer)->get('/api/parcels/map?bbox=121.05,14.595,121.0503,14.5953')->getContent(), true);
    expect(count($small['features']))->toBeGreaterThan(0)->toBeLessThan(20);

    $none = json_decode($this->actingAs($this->viewer)->get('/api/parcels/map?bbox=120,15,120.01,15.01')->getContent(), true);
    expect($none['features'])->toBe([]);

    $commercial = json_decode($this->actingAs($this->viewer)->get('/api/parcels/map?bbox=121,14.5,121.1,14.7&classification=C')->getContent(), true);
    expect(collect($commercial['features'])->pluck('properties.classification')->unique()->all())->toBeIn([['C'], []]);
});

it('simplifies shapes when zoomed out, never when zoomed in', function () {
    FakeParcelGenerator::run($this->lgu, 200, [121.05, 14.595]);
    $bbox = 'bbox=121.04,14.59,121.07,14.62';
    $size = fn (string $q) => strlen($this->actingAs($this->viewer)->get("/api/parcels/map?{$bbox}&{$q}")->assertOk()->getContent());

    $full = json_decode($this->actingAs($this->viewer)->get("/api/parcels/map?{$bbox}&zoom=20")->getContent(), true);
    $far = json_decode($this->actingAs($this->viewer)->get("/api/parcels/map?{$bbox}&zoom=15")->getContent(), true);
    expect($far['features'])->toHaveCount(200)
        ->and($size('zoom=15'))->toBeLessThan($size('zoom=20'))
        ->and($size('zoom=20'))->toBe($size(''))
        // Simplifying drops no parcel.
        ->and(collect($far['features'])->pluck('id')->all())->toBe(collect($full['features'])->pluck('id')->all());
});

it('picks about half a pixel of tolerance for each zoom level', function () {
    expect(ParcelMapController::detailFor(null))->toBe([0.0, 7])
        ->and(ParcelMapController::detailFor(19))->toBe([0.0, 7])
        ->and(ParcelMapController::detailFor(17)[1])->toBe(6)
        ->and(ParcelMapController::detailFor(12)[1])->toBe(5);
    // At zoom 15 a pixel is about 4.8 m at the equator; half of it in degrees:
    expect(ParcelMapController::detailFor(15)[0] * 111320)->toBeGreaterThan(2.0)->toBeLessThan(2.6);
});

it('rejects a malformed bounding box', function (string $bbox) {
    $this->actingAs($this->viewer)->getJson('/api/parcels/map?bbox='.$bbox)->assertUnprocessable()->assertJsonValidationErrors('bbox');
})->with(['121,14,121.1', '121,14,a,15', '121.1,14,121,15', '200,14,201,15']);

it('refuses to make fake parcels in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => FakeParcelGenerator::run($this->lgu, 10))->toThrow(RuntimeException::class);
    $this->artisan('parcels:fake', ['--count' => 10])->assertFailed();
});

<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;

/*
 * Drawing tools (plan Week 6): drawn parcels become drafts in the barangay they lie in,
 * earlier shapes are kept, and overlaps are refused unless accepted.
 */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->greenhills = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    // Greenhills' outline: a 200 m square from 121.0500, 14.6000.
    DB::update('update barangays set boundary = ST_Multi(ST_GeomFromGeoJSON(?)) where id = ?', [json_encode(drawnLot(121.0500, 14.6000, 200, 200) + ['crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:4326']]]), $this->greenhills->id]);
    foreach (['mapper' => Role::TaxMapper, 'encoder' => Role::Encoder, 'assessor' => Role::Assessor] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
});

/** A w × h metre rectangle with its south-west corner at lng, lat. */
function drawnLot(float $lng, float $lat, float $w = 20, float $h = 25): array
{
    $dLat = $h / 111320;
    $dLng = $w / (111320 * cos(deg2rad($lat)));

    return ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + $dLng, $lat], [$lng + $dLng, $lat + $dLat], [$lng, $lat + $dLat], [$lng, $lat]]]];
}

/** Metres east as degrees of longitude at San Juan's latitude. */
function eastOf(float $lng, float $metres): float
{
    return $lng + $metres / (111320 * cos(deg2rad(14.6)));
}

it('saves a drawing as a draft in the barangay it lies in, without a class', function () {
    $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => drawnLot(121.0510, 14.6005)])
        ->assertCreated()
        ->assertJsonPath('data.barangay.name', 'Greenhills')
        ->assertJsonPath('data.assessment_status', 'draft')
        ->assertJsonPath('data.classification', null)
        ->assertJsonPath('data.pin', null);
});

it('asks for the barangay when the drawing is outside every outline', function () {
    $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => drawnLot(121.0300, 14.6005)])
        ->assertUnprocessable()->assertJsonValidationErrors(['barangay_id' => 'not inside any barangay outline']);

    $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => drawnLot(121.0300, 14.6005), 'barangay_id' => $this->greenhills->id])
        ->assertCreated();
});

it('still needs a barangay and class for a parcel without a shape', function () {
    $this->actingAs($this->mapper)->postJson('/api/parcels', ['lot_no' => '5'])
        ->assertUnprocessable()->assertJsonValidationErrors(['barangay_id', 'classification']);
});

it('refuses an overlapping shape with the overlaps, and saves it once accepted', function () {
    $this->actingAs($this->assessor)->postJson('/api/parcels', ['geometry' => drawnLot(121.0510, 14.6005), 'pin' => '137-14-021-01-001'])->assertCreated();
    // 10 m east: overlaps the first lot by 10 × 25 = 250 m².
    $shifted = drawnLot(eastOf(121.0510, 10), 14.6005);

    $response = $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => $shifted])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['geometry' => 'overlaps 1 parcel'])
        ->assertJsonPath('overlaps.type', 'FeatureCollection')
        ->assertJsonPath('overlaps.features.0.properties.pin', '137-14-021-01-001')
        ->assertJsonPath('overlaps.features.0.geometry.type', 'Polygon');
    expect($response->json('overlaps.features.0.properties.overlap_sqm'))->toBeGreaterThan(245.0)->toBeLessThan(255.0)
        ->and(Parcel::withoutGlobalScopes()->count())->toBe(1);

    $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => $shifted, 'accept_overlaps' => true])->assertCreated();
});

it('ignores overlaps within the LGU tolerance', function () {
    $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => drawnLot(121.0510, 14.6005)])->assertCreated();
    // 0.02 m east of the first lot's edge, backwards: a 0.02 × 25 = 0.5 m² overlap.
    $touching = drawnLot(eastOf(121.0510, 19.98), 14.6005);

    $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => $touching])->assertCreated();
});

it('checks a shape before saving, leaving out the parcel being edited', function () {
    $first = $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => drawnLot(121.0510, 14.6005)])->json('data.id');
    $moved = drawnLot(eastOf(121.0510, 5), 14.6005);

    $this->actingAs($this->encoder)->postJson('/api/parcels/shape-check', ['geometry' => $moved])
        ->assertOk()
        ->assertJsonPath('data.barangay_id', $this->greenhills->id)
        ->assertJsonPath('data.tolerance_sqm', 1)
        ->assertJsonCount(1, 'data.overlaps.features');
    $this->actingAs($this->encoder)->postJson('/api/parcels/shape-check', ['geometry' => $moved, 'ignore_parcel_id' => $first])
        ->assertOk()->assertJsonCount(0, 'data.overlaps.features');
});

it('keeps each earlier shape when the shape changes', function () {
    $id = $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => drawnLot(121.0510, 14.6005)])->json('data.id');
    $this->app['auth']->forgetGuards();

    // Details only: no earlier shape to keep.
    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$id}", ['version' => 1, 'lot_no' => '3'])->assertOk();
    expect(DB::table('parcel_geometry_versions')->count())->toBe(0);

    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$id}", ['version' => 2, 'geometry' => drawnLot(121.0510, 14.6005, 30, 25)])
        ->assertOk()->assertJsonPath('data.version', 3);
    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$id}", ['version' => 3, 'geometry' => drawnLot(121.0510, 14.6005, 40, 25)])->assertOk();

    $shapes = $this->actingAs($this->encoder)->getJson("/api/parcels/{$id}/shapes")->assertOk()->json('data');
    expect(array_column($shapes, 'version'))->toBe([3, 2])
        ->and(array_column($shapes, 'replaced_by'))->toBe([$this->mapper->name, $this->mapper->name])
        ->and($shapes[0]['area_sqm'])->toBeGreaterThan(745.0)->toBeLessThan(755.0)   // the 30 m wide shape
        ->and($shapes[1]['area_sqm'])->toBeGreaterThan(495.0)->toBeLessThan(505.0)
        ->and($shapes[0]['geometry']['type'])->toBe('MultiPolygon');
});

it('lets only those who edit shapes draw, and deletes drawn drafts', function () {
    $this->actingAs($this->encoder)->postJson('/api/parcels', ['geometry' => drawnLot(121.0510, 14.6005)])->assertForbidden();

    $id = $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => drawnLot(121.0510, 14.6005)])->json('data.id');
    $this->actingAs($this->mapper)->deleteJson("/api/parcels/{$id}")->assertNoContent();
    expect(Parcel::withoutGlobalScopes()->count())->toBe(0);
});

<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Building;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use OwenIt\Auditing\Models\Audit;

/* Buildings on parcels (plan Days 56-58). */

beforeEach(function () {
    config(['audit.console' => true]);
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->brgy = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['encoder' => Role::Encoder, 'viewer' => Role::Viewer, 'mapper' => Role::TaxMapper] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    // A 20 x 25 m lot from 121.05, 14.6.
    $this->parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->brgy->id, 'section' => 1,
        'pin' => '116-02-021-01-020', 'geom' => ParcelFactory::rectangle(121.05, 14.6)])->refresh();
});

/** A square footprint of `metres` from its south-west corner, `east`/`north` metres into the lot. */
function footprint(float $east, float $north, float $metres): array
{
    $dx = 1 / (111320 * cos(deg2rad(14.6)));
    $dy = 1 / 110574;
    [$x, $y] = [121.05 + $east * $dx, 14.6 + $north * $dy];

    return ['type' => 'Polygon', 'coordinates' => [[[$x, $y], [$x + $metres * $dx, $y], [$x + $metres * $dx, $y + $metres * $dy], [$x, $y + $metres * $dy], [$x, $y]]]];
}

it('records a building with a footprint and works out its area', function () {
    $b = $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", [
        'kind' => 'residential', 'label' => 'Main house', 'floors' => 2, 'floor_area_sqm' => 180, 'year_built' => 1998,
        'structure' => 'concrete', 'condition' => 'good', 'geometry' => footprint(2, 2, 10),
    ])->assertCreated()
        ->assertJsonPath('data.label', 'Main house')
        ->assertJsonPath('data.geometry.type', 'MultiPolygon')
        ->assertJsonPath('data.warnings', [])
        ->json('data');
    expect($b['footprint_area_sqm'])->toEqualWithDelta(100, 1);

    $this->actingAs($this->viewer)->getJson("/api/parcels/{$this->parcel->id}/buildings")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'residential');
    $this->actingAs($this->viewer)->getJson('/api/buildings/map?bbox=121.04,14.59,121.06,14.61')->assertOk()
        ->assertJsonPath('features.0.properties.label', 'Main house');
});

it('warns when a building lies outside its parcel, for footprints and points', function () {
    // Half of a 10 m square past the lot's east edge (20 m).
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'commercial', 'geometry' => footprint(15, 5, 10)])
        ->assertCreated()->assertJsonPath('data.warnings.0.code', 'outside_parcel');
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'accessory', 'geometry' => ['type' => 'Point', 'coordinates' => [121.06, 14.61]]])
        ->assertCreated()->assertJsonPath('data.geometry.type', 'Point')->assertJsonPath('data.warnings.0.message', 'The building is outside its parcel.');
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'accessory', 'geometry' => ['type' => 'Point', 'coordinates' => [121.0501, 14.6001]]])
        ->assertCreated()->assertJsonPath('data.warnings', []);
});

it('updates with a version check and audits the change, and deletes', function () {
    $b = $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'residential', 'geometry' => footprint(2, 2, 10)])->json('data');

    $this->actingAs($this->encoder)->patchJson("/api/buildings/{$b['id']}", ['version' => $b['version'] + 1, 'floors' => 3])->assertStatus(409);
    $saved = $this->actingAs($this->encoder)->patchJson("/api/buildings/{$b['id']}", ['version' => $b['version'], 'floors' => 3, 'geometry' => footprint(2, 2, 12)])
        ->assertOk()->assertJsonPath('data.floors', 3)->json('data');
    expect($saved['footprint_area_sqm'])->toEqualWithDelta(144, 1)
        ->and($saved['version'])->toBe($b['version'] + 1);
    $audit = Audit::where('auditable_type', Building::class)->where('event', 'updated')->sole();
    expect($audit->new_values)->toMatchArray(['floors' => 3])->and($audit->new_values)->toHaveKey('footprint_area_sqm');

    // Removing the shape keeps the building.
    $this->actingAs($this->encoder)->patchJson("/api/buildings/{$b['id']}", ['version' => $saved['version'], 'geometry' => null])
        ->assertOk()->assertJsonPath('data.geometry', null)->assertJsonPath('data.footprint_area_sqm', null);

    $this->actingAs($this->encoder)->deleteJson("/api/buildings/{$b['id']}")->assertNoContent();
    expect(Building::count())->toBe(0);
});

it('checks the shape and the fields', function () {
    $url = "/api/parcels/{$this->parcel->id}/buildings";
    $this->actingAs($this->encoder)->postJson($url, ['kind' => 'castle'])->assertUnprocessable()->assertJsonValidationErrors('kind');
    $this->actingAs($this->encoder)->postJson($url, ['kind' => 'residential', 'floors' => 0, 'year_built' => 1500])->assertJsonValidationErrors(['floors', 'year_built']);
    $this->actingAs($this->encoder)->postJson($url, ['kind' => 'residential', 'geometry' => ['type' => 'Point', 'coordinates' => [10, 50]]])
        ->assertJsonPath('errors.geometry.0', 'The building is not in the Philippines.');
    $this->actingAs($this->encoder)->postJson($url, ['kind' => 'residential', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[121.05, 14.6], [121.05001, 14.6], [121.05, 14.6]]]]])
        ->assertJsonValidationErrors('geometry');
    $this->actingAs($this->encoder)->postJson($url, ['kind' => 'residential', 'geometry' => ['type' => 'LineString', 'coordinates' => [[121.05, 14.6], [121.06, 14.6]]]])
        ->assertJsonValidationErrors('geometry.type');
    // A building without a shape is fine (drawn later).
    $this->actingAs($this->encoder)->postJson($url, ['kind' => 'residential'])->assertCreated()->assertJsonPath('data.geometry', null);
});

it('keeps building changes to those who edit, and to active parcels', function () {
    $this->actingAs($this->viewer)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'residential'])->assertForbidden();
    $this->parcel->forceFill(['retired_at' => now()])->save();
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'residential'])->assertForbidden();
});

it('moves buildings to the new parcels on a split, and keeps a parcel with buildings from deletion', function () {
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'residential', 'geometry' => footprint(1, 1, 5)])->assertCreated();
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/buildings", ['kind' => 'commercial', 'geometry' => footprint(14, 1, 5)])->assertCreated();
    $middle = 121.05 + 10 / (111320 * cos(deg2rad(14.6)));
    $children = $this->actingAs($this->mapper)->postJson("/api/parcels/{$this->parcel->id}/split", [
        'version' => $this->parcel->version, 'line' => ['type' => 'LineString', 'coordinates' => [[$middle, 14.5999], [$middle, 14.6004]]],
    ])->assertCreated()->json('data');

    $where = Building::orderBy('id')->pluck('parcel_id')->all();
    expect($where[0])->not->toBe($where[1])
        ->and($where)->each->toBeIn(array_column($children, 'id'));

    // A draft child with a building cannot be deleted.
    $this->actingAs($this->mapper)->deleteJson("/api/parcels/{$where[0]}")->assertUnprocessable()->assertJsonPath('message', 'This parcel has 1 building. Remove them first.');
});

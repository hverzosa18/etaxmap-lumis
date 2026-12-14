<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\Section;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;

/* Tax map sections inside each barangay (plan Day 39). */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->greenhills = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    // Greenhills: a 200 m square from 121.0500, 14.6000.
    DB::update('update barangays set boundary = ST_Multi(ST_GeomFromGeoJSON(?)) where id = ?',
        [json_encode(sectionSquare(121.05, 14.6, 200) + ['crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:4326']]]), $this->greenhills->id]);
    foreach (['mapper' => Role::TaxMapper, 'encoder' => Role::Encoder] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
});

/** A square of the given size in metres, south-west corner at lng, lat. */
function sectionSquare(float $lng, float $lat, float $metres): array
{
    $dLat = $metres / 111320;
    $dLng = $metres / (111320 * cos(deg2rad($lat)));

    return ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + $dLng, $lat], [$lng + $dLng, $lat + $dLat], [$lng, $lat + $dLat], [$lng, $lat]]]];
}

function sectionParcel(int $section, float $lng, float $lat): Parcel
{
    return Parcel::factory()->create([
        'lgu_id' => test()->lgu->id, 'barangay_id' => test()->greenhills->id, 'section' => $section, 'geom' => ParcelFactory::rectangle($lng, $lat),
    ]);
}

it('traces sections from the parcels\' section numbers, filling the barangay', function () {
    // Section 1 in the west half, section 2 in the east half.
    foreach ([0.0002, 0.0006] as $dLat) {
        sectionParcel(1, 121.0503, 14.6 + $dLat);
        sectionParcel(1, 121.0507, 14.6 + $dLat);
        sectionParcel(2, 121.0512, 14.6 + $dLat);
        sectionParcel(2, 121.0516, 14.6 + $dLat);
    }

    $this->actingAs($this->mapper)->postJson('/api/sections/trace')->assertOk()
        ->assertJsonPath('data.created', 2)->assertJsonPath('data.traced', 2);

    $areas = DB::select('select number, ST_Area(boundary::geography) as area from sections order by number');
    $barangay = (float) DB::scalar('select ST_Area(boundary::geography) from barangays where id = ?', [$this->greenhills->id]);
    expect($areas)->toHaveCount(2)
        ->and($areas[0]->area + $areas[1]->area)->toEqualWithDelta($barangay, $barangay * 0.01)
        ->and($areas[0]->area)->toBeGreaterThan($barangay * 0.3);

    $this->actingAs($this->encoder)->getJson('/api/sections')->assertOk()
        ->assertJsonPath('data.0.number', 1)->assertJsonPath('data.0.parcels', 4)->assertJsonPath('data.0.without_pin', 4)
        ->assertJsonPath('data.0.boundary_source', 'traced');
    $this->actingAs($this->encoder)->getJson('/api/sections/map')->assertOk()->assertJsonCount(2, 'features')
        ->assertJsonPath('features.0.properties.provisional', true);
});

it('draws, renames and removes sections', function () {
    $id = $this->actingAs($this->mapper)->postJson('/api/sections', [
        'barangay_id' => $this->greenhills->id, 'number' => 3, 'name' => 'Ortigas side', 'geometry' => sectionSquare(121.05, 14.6, 100),
    ])->assertCreated()->assertJsonPath('data.boundary_source', 'drawn')->assertJsonPath('data.geometry.type', 'MultiPolygon')->json('data.id');

    $this->actingAs($this->mapper)->postJson('/api/sections', ['barangay_id' => $this->greenhills->id, 'number' => 3])
        ->assertUnprocessable()->assertJsonValidationErrors('number');
    $this->actingAs($this->encoder)->postJson('/api/sections', ['barangay_id' => $this->greenhills->id, 'number' => 4])->assertForbidden();
    $this->actingAs($this->mapper)->patchJson("/api/sections/{$id}", ['name' => 'Wack-Wack side'])->assertOk()->assertJsonPath('data.name', 'Wack-Wack side');

    // A drawn parcel inside the outline gets the section.
    $parcel = $this->actingAs($this->mapper)->postJson('/api/parcels', ['geometry' => sectionSquare(121.0502, 14.6002, 20)])
        ->assertCreated()->assertJsonPath('data.section', 3)->json('data');

    $this->actingAs($this->mapper)->deleteJson("/api/sections/{$id}")->assertUnprocessable();
    Parcel::whereKey($parcel['id'])->delete();
    $this->actingAs($this->mapper)->deleteJson("/api/sections/{$id}")->assertNoContent();
    expect(Section::count())->toBe(0);
});

it('keeps drawn outlines when tracing again', function () {
    sectionParcel(1, 121.0503, 14.6002);
    $this->actingAs($this->mapper)->postJson('/api/sections', ['barangay_id' => $this->greenhills->id, 'number' => 1, 'geometry' => sectionSquare(121.05, 14.6, 50)])->assertCreated();

    $this->actingAs($this->mapper)->postJson('/api/sections/trace')->assertOk()->assertJsonPath('data.traced', 0)->assertJsonPath('data.kept', 1);
    expect(Section::sole()->boundary_source)->toBe('drawn');
});

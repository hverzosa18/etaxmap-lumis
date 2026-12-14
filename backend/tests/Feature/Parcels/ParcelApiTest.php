<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Models\Audit;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->barangay = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['mapper' => Role::TaxMapper, 'encoder' => Role::Encoder, 'viewer' => Role::Viewer, 'assessor' => Role::Assessor] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
});

/** About 20 × 25 m in San Juan City, south-west corner at lng, lat. */
function lot(float $lng = 121.0450, float $lat = 14.6000, float $w = 20, float $h = 25): array
{
    $dLat = $h / 111320;
    $dLng = $w / (111320 * cos(deg2rad($lat)));

    return ['type' => 'Polygon', 'coordinates' => [[[$lng, $lat], [$lng + $dLng, $lat], [$lng + $dLng, $lat + $dLat], [$lng, $lat + $dLat], [$lng, $lat]]]];
}

function newParcel(array $overrides = []): array
{
    return array_merge(['barangay_id' => test()->barangay->id, 'classification' => 'R', 'lot_no' => '12', 'geometry' => lot()], $overrides);
}

it('creates a parcel and the database computes its area', function () {
    $response = $this->actingAs($this->assessor)->postJson('/api/parcels', newParcel(['pin' => '1371402101001']))
        ->assertCreated()
        ->assertJsonPath('data.pin', '137-14-021-01-001')
        ->assertJsonPath('data.section', 1)
        ->assertJsonPath('data.barangay.name', 'Greenhills')
        ->assertJsonPath('data.geometry.type', 'MultiPolygon')
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('meta.geometry_repaired', false);

    expect($response->json('data.area_sqm'))->toBeGreaterThan(495.0)->toBeLessThan(505.0);
});

it('repairs a self-intersecting shape and says so', function () {
    // A bow-tie: the edges cross in the middle.
    $bowtie = ['type' => 'Polygon', 'coordinates' => [[[121.045, 14.600], [121.0452, 14.6002], [121.0452, 14.600], [121.045, 14.6002], [121.045, 14.600]]]];

    $response = $this->actingAs($this->mapper)->postJson('/api/parcels', newParcel(['geometry' => $bowtie]))
        ->assertCreated()
        ->assertJsonPath('meta.geometry_repaired', true);

    expect($response->json('meta.geometry_repair_reason'))->toContain('Self-intersection');
    expect(DB::scalar('select ST_IsValid(geom) from parcels where id = ?', [$response->json('data.id')]))->toBeTrue();
});

it('rejects parcels that break the rules', function (array $input, string $field) {
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'pin' => '137-14-021-01-002']);

    $this->actingAs($this->assessor)->postJson('/api/parcels', newParcel($input))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'PIN in the wrong format' => [['pin' => '137-14-021'], 'pin'],
    'PIN already used' => [['pin' => '137-14-021-01-002'], 'pin'],
    'class the LGU does not use' => [['classification' => 'X'], 'classification'],
    'shape outside the Philippines' => [['geometry' => lot(2.35, 48.85)], 'geometry'],
    'latitude and longitude swapped' => [['geometry' => lot(14.6, 121.04)], 'geometry'],
    'not a polygon' => [['geometry' => ['type' => 'Point', 'coordinates' => [121.04, 14.6]]], 'geometry.type'],
    'garbage coordinates' => [['geometry' => ['type' => 'Polygon', 'coordinates' => [['x']]]], 'geometry'],
    'assessed without a FAAS' => [['assessment_status' => 'assessed'], 'assessment_status'],
]);

it('warns when the mapped area is far from the titled area', function () {
    $this->actingAs($this->mapper)->postJson('/api/parcels', newParcel(['titled_area_sqm' => 400]))
        ->assertCreated()
        ->assertJsonPath('data.warnings.0.code', 'area_mismatch')
        ->assertJsonPath('data.area_difference_percent', fn ($p) => $p > 20 && $p < 30);

    $this->actingAs($this->mapper)->postJson('/api/parcels', newParcel(['titled_area_sqm' => 490, 'lot_no' => '13', 'geometry' => lot(121.0460)]))
        ->assertCreated()->assertJsonPath('data.warnings', []);
});

it('lets encoders edit details but only mappers change shapes', function () {
    config(['audit.console' => true]); // tests run from the console, where auditing is off
    $parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id]);
    $owner = Owner::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'name' => 'Ana D. Reyes']);

    $this->actingAs($this->encoder)->patchJson("/api/parcels/{$parcel->id}", ['version' => 1, 'owner_id' => $owner->id, 'title_no' => 'TCT-12345'])
        ->assertOk()->assertJsonPath('data.owner.name', 'Ana D. Reyes')->assertJsonPath('data.version', 2);
    $this->actingAs($this->encoder)->patchJson("/api/parcels/{$parcel->id}", ['version' => 2, 'geometry' => lot(121.05)])
        ->assertForbidden();
    $this->actingAs($this->viewer)->patchJson("/api/parcels/{$parcel->id}", ['version' => 2, 'lot_no' => '9'])
        ->assertForbidden();

    $old = $parcel->fresh()->area_sqm;
    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$parcel->id}", ['version' => 2, 'geometry' => lot(121.05, 14.6, 40, 25)])
        ->assertOk()->assertJsonPath('data.area_sqm', fn ($a) => $a > $old * 1.9);

    $audit = Audit::where('auditable_type', Parcel::class)->where('auditable_id', $parcel->id)->latest('id')->first();
    expect($audit->new_values)->toMatchArray(['geometry' => 'changed'])
        ->and($audit->old_values['geometry'])->toContain('m²');
});

it('leaves PINs typed by hand to Assessors', function () {
    $parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'pin' => '137-14-021-01-007']);

    // Sending the PIN unchanged, in any format, is fine: forms send every field.
    $this->actingAs($this->encoder)->patchJson("/api/parcels/{$parcel->id}", ['version' => 1, 'pin' => '13714021 01007', 'lot_no' => '7'])->assertOk();
    $this->actingAs($this->encoder)->patchJson("/api/parcels/{$parcel->id}", ['version' => 2, 'pin' => '137-14-021-01-008'])->assertForbidden();
    $this->actingAs($this->encoder)->patchJson("/api/parcels/{$parcel->id}", ['version' => 2, 'pin' => null])->assertForbidden();
    // Tax Mappers use PIN Assignment, where a PIN other than the suggested one needs an Assessor.
    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$parcel->id}", ['version' => 2, 'pin' => '137-14-021-01-008'])->assertForbidden();
    $this->actingAs($this->assessor)->patchJson("/api/parcels/{$parcel->id}", ['version' => 2, 'pin' => '137-14-021-01-008'])
        ->assertOk()->assertJsonPath('data.pin', '137-14-021-01-008');
});

it('refuses to overwrite changes someone else saved first', function () {
    $parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id]);

    $this->actingAs($this->encoder)->patchJson("/api/parcels/{$parcel->id}", ['version' => 1, 'lot_no' => 'A'])->assertOk();
    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$parcel->id}", ['version' => 1, 'lot_no' => 'B'])->assertStatus(409);
    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$parcel->id}", ['lot_no' => 'B'])->assertUnprocessable();

    expect($parcel->fresh()->lot_no)->toBe('A');
});

it('shows tax status only to assessors and the treasurer', function () {
    $parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'tax_status' => 'delinquent']);

    $this->actingAs($this->assessor)->getJson("/api/parcels/{$parcel->id}")->assertJsonPath('data.tax_status', 'delinquent');
    $this->actingAs($this->viewer)->getJson("/api/parcels/{$parcel->id}")->assertJsonMissingPath('data.tax_status');
    // Nor can others filter by it, which would reveal it.
    $this->actingAs($this->viewer)->getJson('/api/parcels?filter[tax_status]=delinquent')->assertBadRequest();
});

it('looks up a parcel by PIN with or without dashes', function () {
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'pin' => '137-14-021-03-045']);

    $this->actingAs($this->viewer)->getJson('/api/parcels/by-pin/13714021030 45')->assertOk()->assertJsonPath('data.pin', '137-14-021-03-045');
    $this->actingAs($this->viewer)->getJson('/api/parcels/by-pin/137-14-021-03-045')->assertOk();
    $this->actingAs($this->viewer)->getJson('/api/parcels/by-pin/999-99-999-99-999')->assertNotFound();
});

it('filters parcels and pages through them with a cursor', function () {
    $other = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Isabelita')->sole();
    Parcel::factory()->count(5)->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id]);
    Parcel::factory()->count(3)->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $other->id, 'classification' => 'C']);
    Parcel::factory()->withoutGeometry()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $other->id, 'title_no' => 'TCT-77777']);

    $this->actingAs($this->viewer)->getJson("/api/parcels?filter[barangay_id]={$other->id}")->assertJsonCount(4, 'data');
    $this->actingAs($this->viewer)->getJson('/api/parcels?filter[classification]=C')->assertJsonCount(3, 'data');
    $this->actingAs($this->viewer)->getJson('/api/parcels?filter[has_geometry]=false')->assertJsonCount(1, 'data');
    $this->actingAs($this->viewer)->getJson('/api/parcels?filter[q]=tct-777')->assertJsonCount(1, 'data');

    $first = $this->actingAs($this->viewer)->getJson('/api/parcels?per_page=4')->assertJsonCount(4, 'data');
    $seen = collect($first->json('data'))->pluck('id');
    $next = $first->json('meta.next_cursor');
    while ($next) {
        $page = $this->actingAs($this->viewer)->getJson('/api/parcels?per_page=4&cursor='.$next);
        $seen = $seen->merge(collect($page->json('data'))->pluck('id'));
        $next = $page->json('meta.next_cursor');
    }
    expect($seen)->toHaveCount(9)->and($seen->unique())->toHaveCount(9);
});

it('deletes only draft parcels', function () {
    $draft = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'assessment_status' => 'draft']);
    $assessed = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'assessment_status' => 'assessed']);

    $this->actingAs($this->mapper)->deleteJson("/api/parcels/{$assessed->id}")->assertForbidden();
    $this->actingAs($this->encoder)->deleteJson("/api/parcels/{$draft->id}")->assertForbidden();
    $this->actingAs($this->mapper)->deleteJson("/api/parcels/{$draft->id}")->assertNoContent();
});

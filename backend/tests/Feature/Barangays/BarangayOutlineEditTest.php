<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Models\Audit;

/* Editing a barangay's outline on the Tax Map. */

beforeEach(function () {
    config(['audit.console' => true]);
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->admin = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->admin->setLguRole(Role::SystemAdmin);
    $this->mapper = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->mapper->setLguRole(Role::TaxMapper);

    // Greenhills and Isabelita side by side, sharing an edge at 121.044; a parcel in Greenhills.
    $this->greenhills = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    $this->isabelita = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Isabelita')->sole();
    foreach ([[$this->greenhills, 121.040], [$this->isabelita, 121.044]] as [$b, $lng]) {
        DB::update("update barangays set boundary = ST_Multi(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)), boundary_source = 'traced' where id = ?",
            [json_encode(['type' => 'Polygon', 'coordinates' => outlineSquare($lng, 14.600, 0.004)]), $b->id]);
    }
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->greenhills->id, 'pin' => '116-02-021-01-001',
        'geom' => ParcelFactory::rectangle(121.0410, 14.6010, 30, 30)]);
});

afterEach(fn () => RowLevelSecurity::reset());

/** A square from its south-west corner, as a GeoJSON polygon's rings. */
function outlineSquare(float $lng, float $lat, float $size): array
{
    return [[[$lng, $lat], [$lng + $size, $lat], [$lng + $size, $lat + $size], [$lng, $lat + $size], [$lng, $lat]]];
}

function outline(float $lng, float $lat, float $size): array
{
    return ['type' => 'Polygon', 'coordinates' => outlineSquare($lng, $lat, $size)];
}

it('saves an outline edited on the map, keeping the earlier one, with the reason in the audit log', function () {
    $url = "/api/barangays/{$this->greenhills->id}/boundary";
    $this->actingAs($this->admin)->getJson($url)->assertOk()
        ->assertJsonPath('data.boundary_source', 'traced')
        ->assertJsonPath('data.geometry.type', 'MultiPolygon')
        ->assertJsonPath('data.versions', []);

    $this->actingAs($this->admin)->putJson($url, ['geometry' => outline(121.0402, 14.6002, 0.0036), 'reason' => 'Corrected along the creek'])
        ->assertOk()
        ->assertJsonPath('data.boundary_source', 'drawn')
        ->assertJsonPath('data.versions.0.boundary_source', 'traced')
        ->assertJsonPath('data.versions.0.replaced_how', 'drawn')
        ->assertJsonPath('data.versions.0.reason', 'Corrected along the creek')
        ->assertJsonPath('data.versions.0.replaced_by', $this->admin->name);

    $audit = Audit::where('event', 'boundary_updated')->where('auditable_id', $this->greenhills->id)->sole();
    expect($audit->user_id)->toBe($this->admin->id)
        ->and($audit->lgu_id)->toBe($this->lgu->id)
        ->and($audit->new_values['boundary'])->toBe('edited on the map: Corrected along the creek')
        ->and($audit->old_values['boundary'])->toBe('traced outline');

    // The city outline and the barangay layer follow at once.
    $this->actingAs($this->admin)->getJson('/api/barangays/boundaries')->assertOk()
        ->assertJsonPath('features.0.properties.provisional', false);
});

it('asks to confirm an outline that overlaps a neighbour or leaves parcels outside, then can restore the earlier one', function () {
    $url = "/api/barangays/{$this->greenhills->id}/boundary";
    // Moved east: into Isabelita, and off the parcel.
    $moved = outline(121.042, 14.600, 0.004);
    $check = $this->actingAs($this->admin)->putJson($url, ['geometry' => $moved])
        ->assertUnprocessable()->assertJsonValidationErrors('geometry')
        ->json('check');
    expect($check['overlaps'][0]['barangay'])->toBe('Isabelita')
        ->and($check['overlaps'][0]['overlap_sqm'])->toBeGreaterThan(40000)
        ->and($check['overlaps'][0]['geometry']['type'])->toBeIn(['Polygon', 'MultiPolygon'])
        ->and($check['parcels_outside'])->toBe(1)
        ->and($check['sample_pins'])->toBe(['116-02-021-01-001'])
        ->and(DB::table('barangay_boundary_versions')->count())->toBe(0);

    $saved = $this->actingAs($this->admin)->putJson($url, ['geometry' => $moved, 'accept_warnings' => true])->assertOk()->json('data');
    expect($saved['versions'])->toHaveCount(1);

    // Restoring the earlier outline is another save, kept and audited as such.
    $this->actingAs($this->admin)->putJson($url, ['geometry' => $saved['versions'][0]['geometry'], 'restored' => true])
        ->assertOk()->assertJsonPath('data.versions.0.replaced_how', 'restored')
        ->assertJsonCount(2, 'data.versions');
    expect(Audit::where('event', 'boundary_updated')->latest('id')->first()->new_values['boundary'])->toBe('an earlier outline restored on the map');
});

it('keeps outline editing to System Admins and checks the shape', function () {
    $url = "/api/barangays/{$this->greenhills->id}/boundary";
    $this->actingAs($this->mapper)->getJson($url)->assertOk();
    $this->actingAs($this->mapper)->putJson($url, ['geometry' => outline(121.0402, 14.6002, 0.0036)])->assertForbidden();

    $this->actingAs($this->admin)->putJson($url, ['geometry' => outline(10.0, 50.0, 0.004)])
        ->assertUnprocessable()->assertJsonPath('errors.geometry.0', 'The outline is not in the Philippines.');
    $this->actingAs($this->admin)->putJson($url, ['geometry' => ['type' => 'Polygon', 'coordinates' => [[[121.04, 14.6], [121.041, 14.6], [121.04, 14.6]]]]])
        ->assertUnprocessable()->assertJsonValidationErrors('geometry');
    $this->actingAs($this->admin)->putJson($url, ['geometry' => ['type' => 'LineString', 'coordinates' => [[121.04, 14.6], [121.05, 14.6]]]])
        ->assertUnprocessable();
    expect(Barangay::find($this->greenhills->id)->boundary_source)->toBe('traced');
});

it('retraces the barangay traced sections inside the new outline and keeps hand-drawn ones', function () {
    $old = json_encode(outline(121.040, 14.600, 0.004));
    foreach ([[1, 'traced'], [2, 'drawn']] as [$number, $source]) {
        DB::insert('insert into sections (lgu_id, barangay_id, number, boundary, boundary_source, created_at, updated_at)
            values (?, ?, ?, ST_Multi(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)), ?, now(), now())', [$this->lgu->id, $this->greenhills->id, $number, $old, $source]);
    }
    DB::table('parcels')->where('barangay_id', $this->greenhills->id)->update(['section' => 1]);

    // Shrunk to the parcel's corner of the barangay.
    $this->actingAs($this->admin)->putJson("/api/barangays/{$this->greenhills->id}/boundary", ['geometry' => outline(121.0405, 14.6005, 0.0015)])->assertOk();

    $outside = fn (int $n) => (float) DB::scalar('select ST_Area(ST_Difference(s.boundary, b.boundary)::geography) from sections s join barangays b on b.id = s.barangay_id where s.barangay_id = ? and s.number = ?', [$this->greenhills->id, $n]);
    // Within the 2 m smoothing of traced sections.
    expect($outside(1))->toBeLessThan(10.0)
        ->and(DB::table('sections')->where('barangay_id', $this->greenhills->id)->where('number', 1)->value('boundary_source'))->toBe('traced')
        ->and($outside(2))->toBeGreaterThan(100000.0);
});

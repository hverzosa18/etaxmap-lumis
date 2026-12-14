<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Models\Audit;

/* Retiring a parcel on its own (a duplicate, recorded in error) and undoing it. */

beforeEach(function () {
    config(['audit.console' => true]);
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->brgy = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['assessor' => Role::Assessor, 'mapper' => Role::TaxMapper] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $this->parcel = Parcel::factory()->create([
        'lgu_id' => $this->lgu->id, 'barangay_id' => $this->brgy->id, 'section' => 1, 'pin' => '116-02-021-01-009',
        'assessment_status' => 'unassessed', 'geom' => ParcelFactory::rectangle(121.05, 14.6),
    ])->refresh();
});

it('retires a parcel with a reason, keeps its PIN, and can undo it', function () {
    $url = "/api/parcels/{$this->parcel->id}";
    $retired = $this->actingAs($this->assessor)->postJson("{$url}/retire", ['version' => $this->parcel->version, 'reason' => 'Duplicate of 116-02-021-01-008'])
        ->assertOk()
        ->assertJsonPath('data.retired_reason', 'Duplicate of 116-02-021-01-008')
        ->assertJsonPath('data.retired_by', $this->assessor->name)
        ->assertJsonPath('data.pin', '116-02-021-01-009')
        ->json('data');
    expect($retired['retired_at'])->not->toBeNull()
        ->and(Parcel::active()->whereKey($this->parcel->id)->exists())->toBeFalse()
        ->and(Audit::where('auditable_id', $this->parcel->id)->where('event', 'updated')->latest('id')->first()->new_values)
        ->toMatchArray(['retired_reason' => 'Duplicate of 116-02-021-01-008', 'retired_by' => $this->assessor->id]);

    // Listed with the retired PINs, with its reason; read-only meanwhile.
    $this->actingAs($this->assessor)->getJson('/api/pins/retired')->assertOk()
        ->assertJsonPath('data.0.kind', 'retired')->assertJsonPath('data.0.reason', 'Duplicate of 116-02-021-01-008');
    $this->actingAs($this->assessor)->patchJson($url, ['version' => $retired['version'], 'lot_no' => '9'])->assertForbidden();
    $this->actingAs($this->assessor)->postJson("{$url}/retire", ['version' => $retired['version'], 'reason' => 'Again'])->assertUnprocessable();

    $this->actingAs($this->assessor)->postJson("{$url}/restore", ['version' => $retired['version']])->assertOk()
        ->assertJsonPath('data.retired_at', null)->assertJsonPath('data.retired_reason', null)->assertJsonPath('data.pin', '116-02-021-01-009');
    expect(Parcel::active()->whereKey($this->parcel->id)->exists())->toBeTrue();
});

it('asks to confirm a restore when parcels were drawn over the shape meanwhile', function () {
    $retired = $this->actingAs($this->assessor)->postJson("/api/parcels/{$this->parcel->id}/retire", ['version' => $this->parcel->version, 'reason' => 'Recorded in error'])->json('data');
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->brgy->id, 'pin' => '116-02-021-01-010', 'geom' => ParcelFactory::rectangle(121.05, 14.6)]);

    $this->actingAs($this->assessor)->postJson("/api/parcels/{$this->parcel->id}/restore", ['version' => $retired['version']])
        ->assertUnprocessable()->assertJsonPath('overlaps.features.0.properties.pin', '116-02-021-01-010');
    expect(Parcel::find($this->parcel->id)->isRetired())->toBeTrue();

    $this->actingAs($this->assessor)->postJson("/api/parcels/{$this->parcel->id}/restore", ['version' => $retired['version'], 'accept_overlaps' => true])->assertOk();
});

it('keeps retiring to Assessors, needs a reason and the current version, and never restores a split parcel', function () {
    $url = "/api/parcels/{$this->parcel->id}";
    $this->actingAs($this->mapper)->postJson("{$url}/retire", ['version' => $this->parcel->version, 'reason' => 'Duplicate'])->assertForbidden();
    $this->actingAs($this->assessor)->postJson("{$url}/retire", ['version' => $this->parcel->version])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($this->assessor)->postJson("{$url}/retire", ['version' => $this->parcel->version + 5, 'reason' => 'Duplicate'])->assertStatus(409);

    // A parcel replaced by a split is restored only by undoing the split, which is not offered.
    $child = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->brgy->id]);
    $this->parcel->forceFill(['retired_at' => now()])->save();
    DB::table('parcel_lineage')->insert(['lgu_id' => $this->lgu->id, 'parent_id' => $this->parcel->id, 'child_id' => $child->id, 'kind' => 'split', 'created_at' => now()]);
    $this->actingAs($this->assessor)->postJson("{$url}/restore", ['version' => $this->parcel->refresh()->version])
        ->assertUnprocessable()->assertJsonPath('message', 'PIN 116-02-021-01-009 was replaced by a split or merge, so it cannot be restored.');
});

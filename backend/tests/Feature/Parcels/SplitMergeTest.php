<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;

/*
 * Split and merge (plan Days 36-37): new parcels are drafts without PINs, the old ones are
 * retired with their PINs, and the lineage is recorded.
 */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->greenhills = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    $this->onse = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Onse')->sole();
    foreach (['mapper' => Role::TaxMapper, 'encoder' => Role::Encoder] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $this->owner = Owner::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'name' => 'Dela Cruz, Juan']);
});

/** A 20 × 25 m parcel in Greenhills with its south-west corner at lng, lat. */
function lotAt(float $lng, float $lat = 14.6, array $attributes = []): Parcel
{
    return Parcel::factory()->create([
        'lgu_id' => test()->lgu->id, 'barangay_id' => test()->greenhills->id, 'section' => 1,
        'owner_id' => test()->owner->id, 'geom' => ParcelFactory::rectangle($lng, $lat), ...$attributes,
    ])->refresh();
}

/** Metres east as degrees of longitude at San Juan's latitude. */
function metresEast(float $lng, float $metres): float
{
    return $lng + $metres / (111320 * cos(deg2rad(14.6)));
}

/** A north-south line across a parcel at lng, from south of it to north of it. */
function cutAt(float $lng, float $lat = 14.6): array
{
    return ['type' => 'LineString', 'coordinates' => [[$lng, $lat - 0.0001], [$lng, $lat + 0.0004]]];
}

it('splits a parcel into drafts and retires the old one with its PIN', function () {
    $parcel = lotAt(121.05, 14.6, ['pin' => '137-14-021-01-001']);
    $middle = metresEast(121.05, 8);

    $preview = $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/split", ['line' => cutAt($middle), 'version' => $parcel->version, 'preview' => true])
        ->assertOk()->assertJsonPath('data.valid', true)->json('data.pieces');
    expect($preview)->toHaveCount(2)
        ->and(array_sum(array_column($preview, 'area_sqm')))->toEqualWithDelta($parcel->area_sqm, 0.5)
        ->and(Parcel::count())->toBe(1);

    $children = $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/split", ['line' => cutAt($middle), 'version' => $parcel->version])
        ->assertCreated()->json('data');
    expect($children)->toHaveCount(2)
        ->and(array_column($children, 'pin'))->toBe([null, null])
        ->and(array_column($children, 'assessment_status'))->toBe(['draft', 'draft'])
        ->and(array_column($children, 'owner_id'))->toBe([$this->owner->id, $this->owner->id])
        ->and(array_column($children, 'section'))->toBe([1, 1])
        ->and($children[0]['area_sqm'])->toEqualWithDelta(300, 3)
        ->and($children[1]['area_sqm'])->toEqualWithDelta(200, 3);

    $old = $parcel->fresh();
    expect($old->retired_at)->not->toBeNull()->and($old->pin)->toBe('137-14-021-01-001')
        ->and(DB::table('parcel_lineage')->where('parent_id', $old->id)->where('kind', 'split')->count())->toBe(2);

    // The old parcel leaves the map and lists, but can still be opened, with what replaced it.
    $this->actingAs($this->mapper)->getJson('/api/parcels')->assertJsonCount(2, 'data');
    $this->actingAs($this->mapper)->getJson('/api/parcels?filter[retired]=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $old->id);
    $map = $this->actingAs($this->mapper)->getJson('/api/parcels/map?bbox=121.04,14.59,121.06,14.61')->json('features');
    expect(array_column($map, 'id'))->not->toContain($old->id)->toHaveCount(2);
    $this->actingAs($this->mapper)->getJson("/api/parcels/{$old->id}")
        ->assertJsonPath('data.retired_at', fn ($v) => $v !== null)
        ->assertJsonCount(2, 'data.children')->assertJsonPath('data.children.0.kind', 'split');
    $this->actingAs($this->mapper)->getJson("/api/parcels/{$children[0]['id']}")
        ->assertJsonPath('data.parents.0.pin', '137-14-021-01-001');

    // Retired parcels are read-only.
    $this->actingAs($this->mapper)->patchJson("/api/parcels/{$old->id}", ['version' => $old->version, 'lot_no' => '9'])->assertForbidden();
    $this->actingAs($this->mapper)->postJson("/api/parcels/{$old->id}/split", ['line' => cutAt($middle), 'version' => $old->version])->assertUnprocessable();
});

it('cuts a parcel into three with two lines', function () {
    $parcel = lotAt(121.05);
    $line = ['type' => 'MultiLineString', 'coordinates' => [cutAt(metresEast(121.05, 5))['coordinates'], cutAt(metresEast(121.05, 12))['coordinates']]];

    $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/split", ['line' => $line, 'version' => $parcel->version])
        ->assertCreated()->assertJsonCount(3, 'data');
});

it('refuses a split that does not cut, a stale version, and users who cannot edit shapes', function () {
    $parcel = lotAt(121.05);

    $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/split", ['line' => cutAt(121.06), 'version' => $parcel->version])
        ->assertUnprocessable()->assertJsonValidationErrors('line');
    $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/split", ['line' => cutAt(metresEast(121.05, 8)), 'version' => $parcel->version + 1])
        ->assertConflict();
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$parcel->id}/split", ['line' => cutAt(metresEast(121.05, 8)), 'version' => $parcel->version])
        ->assertForbidden();
    expect(Parcel::count())->toBe(1)->and($parcel->fresh()->retired_at)->toBeNull();
});

it('merges neighbouring parcels into one draft and retires them', function () {
    $a = lotAt(121.05, 14.6, ['pin' => '137-14-021-01-001']);
    $b = lotAt(metresEast(121.05, 20), 14.6, ['pin' => '137-14-021-01-002']);
    $parcels = [['id' => $a->id, 'version' => $a->version], ['id' => $b->id, 'version' => $b->version]];

    $this->actingAs($this->mapper)->postJson('/api/parcels/merge', ['parcels' => $parcels, 'preview' => true])
        ->assertOk()->assertJsonPath('data.gap_closed', false)
        ->assertJsonPath('data.area_sqm', fn ($area) => abs($area - ($a->area_sqm + $b->area_sqm)) < 0.5);

    $child = $this->actingAs($this->mapper)->postJson('/api/parcels/merge', ['parcels' => $parcels])->assertCreated()->json('data');
    expect($child['pin'])->toBeNull()->and($child['assessment_status'])->toBe('draft')
        ->and($child['owner_id'])->toBe($this->owner->id)
        ->and($child['area_sqm'])->toEqualWithDelta($a->area_sqm + $b->area_sqm, 0.5)
        ->and($child['remarks'])->toContain('137-14-021-01-001')->toContain('137-14-021-01-002')
        ->and($a->fresh()->retired_at)->not->toBeNull()->and($b->fresh()->retired_at)->not->toBeNull()
        ->and(DB::table('parcel_lineage')->where('child_id', $child['id'])->where('kind', 'merge')->count())->toBe(2);
});

it('closes a small gap between parcels when merging, but not a wide one', function () {
    $a = lotAt(121.05);
    $near = lotAt(metresEast(121.05, 20.3));
    $far = lotAt(metresEast(121.05, 60));

    $this->actingAs($this->mapper)->postJson('/api/parcels/merge', ['preview' => true, 'parcels' => [
        ['id' => $a->id, 'version' => $a->version], ['id' => $near->id, 'version' => $near->version],
    ]])->assertOk()->assertJsonPath('data.gap_closed', true)
        ->assertJsonPath('data.geometry.coordinates', fn ($c) => count($c) === 1);

    $this->actingAs($this->mapper)->postJson('/api/parcels/merge', ['parcels' => [
        ['id' => $a->id, 'version' => $a->version], ['id' => $far->id, 'version' => $far->version],
    ]])->assertUnprocessable()->assertJsonValidationErrors('parcel_ids');
});

it('only merges parcels of one barangay that are still in use', function () {
    $a = lotAt(121.05);
    $b = lotAt(metresEast(121.05, 20), 14.6, ['barangay_id' => $this->onse->id]);
    $both = [['id' => $a->id, 'version' => $a->version], ['id' => $b->id, 'version' => $b->version]];

    $this->actingAs($this->mapper)->postJson('/api/parcels/merge', ['parcels' => $both])
        ->assertUnprocessable()->assertJsonValidationErrors('parcel_ids');

    $b->forceFill(['barangay_id' => $this->greenhills->id, 'retired_at' => now()])->save();
    $this->actingAs($this->mapper)->postJson('/api/parcels/merge', ['parcels' => [
        ['id' => $a->id, 'version' => $a->version], ['id' => $b->id, 'version' => $b->fresh()->version],
    ]])->assertUnprocessable();
    $this->actingAs($this->mapper)->postJson('/api/parcels/merge', ['parcels' => [['id' => $a->id, 'version' => $a->version]]])
        ->assertUnprocessable()->assertJsonValidationErrors('parcels');
});

it('leaves retired parcels out of overlap checks', function () {
    $parcel = lotAt(121.05);
    $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/split", ['line' => cutAt(metresEast(121.05, 8)), 'version' => $parcel->version])->assertCreated();

    // A shape over the old parcel overlaps only its two replacements.
    $check = $this->actingAs($this->mapper)->postJson('/api/parcels/shape-check', ['geometry' => json_decode(json_encode(ParcelFactory::rectangle(121.05, 14.6)), true)])->json('data.overlaps.features');
    expect($check)->toHaveCount(2)->and(array_column(array_column($check, 'properties'), 'parcel_id'))->not->toContain($parcel->id);
});

<?php

use App\Domain\Pins\PinGenerator;
use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\PinRequest;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;

/*
 * PIN generator and assignment (plan Days 38 and 40). The default format is
 * province(3)-municipality(2)-barangay(3)-section(2)-parcel(3).
 */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->lgu->forceFill(['config' => ['pin_format' => [
        'separator' => '-',
        'segments' => [['key' => 'province', 'length' => 3], ['key' => 'municipality', 'length' => 2], ['key' => 'barangay', 'length' => 3], ['key' => 'section', 'length' => 2], ['key' => 'parcel', 'length' => 3]],
        'codes' => ['province' => '137', 'municipality' => '14'],
    ]]])->save();
    $this->greenhills = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    $this->greenhills->forceFill(['pin_codes' => ['barangay' => '021']])->save();
    $this->onse = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Onse')->sole();
    foreach (['mapper' => Role::TaxMapper, 'encoder' => Role::Encoder, 'assessor' => Role::Assessor] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
});

function pinParcel(array $attributes = []): Parcel
{
    return Parcel::factory()->create(['lgu_id' => test()->lgu->id, 'barangay_id' => test()->greenhills->id, 'section' => 1, ...$attributes])->refresh();
}

it('suggests and assigns the next PIN in the barangay and section', function () {
    pinParcel(['pin' => '137-14-021-01-007']);
    pinParcel(['pin' => '137-14-021-02-050', 'section' => 2]);
    $first = pinParcel(['assessment_status' => 'draft']);
    $second = pinParcel(['assessment_status' => 'draft']);
    $other = pinParcel(['section' => 2]);

    $pending = $this->actingAs($this->mapper)->getJson('/api/pins/pending')->assertOk()->assertJsonPath('meta.total', 3)->json('data');
    expect(array_column($pending, 'suggested_pin', 'id'))->toBe([
        $first->id => '137-14-021-01-008', $second->id => '137-14-021-01-009', $other->id => '137-14-021-02-051',
    ]);

    $this->actingAs($this->mapper)->postJson("/api/parcels/{$second->id}/pin")->assertOk()->assertJsonPath('data.pin', '137-14-021-01-008');
    $this->actingAs($this->mapper)->postJson("/api/parcels/{$first->id}/pin")->assertOk()->assertJsonPath('data.pin', '137-14-021-01-009');
    expect(DB::table('pin_counters')->where('barangay_id', $this->greenhills->id)->where('section', 1)->value('last_number'))->toBe(9)
        ->and($first->fresh()->pin)->toBe('137-14-021-01-009');

    // A parcel with a PIN keeps it; encoders do not assign PINs.
    $this->actingAs($this->mapper)->postJson("/api/parcels/{$first->id}/pin")->assertUnprocessable()->assertJsonValidationErrors('pin');
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$other->id}/pin")->assertForbidden();
    $this->actingAs($this->encoder)->getJson('/api/pins/pending')->assertForbidden();
});

it('never gives out a PIN twice, retired ones included', function () {
    $old = pinParcel(['pin' => '137-14-021-01-020', 'retired_at' => now()]);
    $draft = pinParcel();

    $this->actingAs($this->mapper)->postJson("/api/parcels/{$draft->id}/pin")->assertJsonPath('data.pin', '137-14-021-01-021');
    // The counter never goes back, even if the highest PIN is gone.
    $old->forceFill(['pin' => null])->save();
    $this->actingAs($this->mapper)->postJson('/api/pins/assign', ['parcel_ids' => [pinParcel()->id, pinParcel()->id]])
        ->assertOk()->assertJsonPath('meta.assigned', 2)
        ->assertJsonPath('data.0.pin', '137-14-021-01-022')->assertJsonPath('data.1.pin', '137-14-021-01-023');
});

it('says what is missing before a PIN can be made', function () {
    $noSection = pinParcel(['section' => null]);
    $noCode = pinParcel(['barangay_id' => $this->onse->id]);

    $pending = collect($this->actingAs($this->mapper)->getJson('/api/pins/pending')->json('data'))->keyBy('id');
    expect($pending[$noSection->id]['suggested_pin'])->toBeNull()
        ->and($pending[$noSection->id]['missing'])->toBe(['the parcel has no section'])
        ->and($pending[$noCode->id]['missing'])->toBe(['Onse has no barangay code for PINs']);

    $this->actingAs($this->mapper)->postJson("/api/parcels/{$noCode->id}/pin")
        ->assertUnprocessable()->assertJsonPath('errors.pin.0', 'Onse has no barangay code for PINs.');
    $this->actingAs($this->mapper)->postJson('/api/pins/assign', ['parcel_ids' => [$noSection->id, $noCode->id]])
        ->assertOk()->assertJsonPath('meta.failed', 2);
});

it('sends a PIN typed by hand to an Assessor, who approves or rejects it', function () {
    $parcel = pinParcel();

    $request = $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/pin-requests", ['pin' => '1371402101100', 'reason' => 'Matches the 1985 tax declaration'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.pin', '137-14-021-01-100')->assertJsonPath('data.suggested_pin', '137-14-021-01-001')
        ->json('data');
    expect($parcel->fresh()->pin)->toBeNull();
    $this->actingAs($this->mapper)->postJson("/api/parcels/{$parcel->id}/pin-requests", ['pin' => '137-14-021-01-101', 'reason' => 'Another try'])
        ->assertUnprocessable();
    $this->actingAs($this->mapper)->postJson("/api/pin-requests/{$request['id']}/approve")->assertForbidden();
    $this->actingAs($this->mapper)->getJson('/api/pins/pending')->assertJsonPath('data.0.request.pin', '137-14-021-01-100');

    $this->actingAs($this->assessor)->postJson("/api/pin-requests/{$request['id']}/approve", ['note' => 'Checked'])
        ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decided_by', $this->assessor->name);
    expect($parcel->fresh()->pin)->toBe('137-14-021-01-100');

    // Rejecting needs a reason the requester can act on.
    $next = pinParcel(['section' => 3]);
    $id = $this->actingAs($this->mapper)->postJson("/api/parcels/{$next->id}/pin-requests", ['pin' => '137-14-021-04-001', 'reason' => 'From the field survey'])->json('data.id');
    $this->actingAs($this->assessor)->postJson("/api/pin-requests/{$id}/reject")->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->actingAs($this->assessor)->postJson("/api/pin-requests/{$id}/reject", ['note' => 'Section 4 is across the street'])
        ->assertOk()->assertJsonPath('data.status', 'rejected');
    expect($next->fresh()->pin)->toBeNull()
        ->and(PinRequest::where('status', 'pending')->count())->toBe(0);
});

it('sets an Assessor\'s own PIN at once, with the section from the PIN', function () {
    $parcel = pinParcel();

    $this->actingAs($this->assessor)->postJson("/api/parcels/{$parcel->id}/pin-requests", ['pin' => '137-14-021-05-001', 'reason' => 'Section 5 per the index map'])
        ->assertCreated()->assertJsonPath('data.status', 'approved');
    expect($parcel->fresh())->pin->toBe('137-14-021-05-001')->section->toBe(5);
});

it('refuses typed PINs that are used, retired or for another barangay', function () {
    pinParcel(['pin' => '137-14-021-01-001', 'retired_at' => now()]);
    $parcel = pinParcel();

    foreach ([
        '137-14-021-01-001' => 'never given out twice',
        '137-14-012-01-005' => 'barangay code',
        '137-99-021-01-005' => 'city/municipality code',
        '137-14' => 'format',
    ] as $pin => $message) {
        $this->actingAs($this->assessor)->postJson("/api/parcels/{$parcel->id}/pin-requests", ['pin' => $pin, 'reason' => 'Testing the rules'])
            ->assertUnprocessable()->assertJsonPath('errors.pin.0', fn ($m) => str_contains($m, $message));
    }
});

it('learns PIN codes from the PINs an LGU already has', function () {
    $this->lgu->forceFill(['config' => []])->save();
    $this->greenhills->forceFill(['pin_codes' => []])->save();
    pinParcel(['pin' => '116-02-021-01-001']);
    pinParcel(['pin' => '116-02-021-03-002']);
    pinParcel(['pin' => '116-02-012-01-001', 'barangay_id' => $this->onse->id]);

    $this->artisan('pins:learn-codes')->assertSuccessful();

    expect($this->lgu->fresh()->config['pin_format']['codes'])->toBe(['province' => '116', 'municipality' => '02'])
        ->and($this->greenhills->fresh()->pin_codes)->toBe(['barangay' => '021'])
        ->and($this->onse->fresh()->pin_codes)->toBe(['barangay' => '012']);

    $draft = pinParcel(['section' => 3]);
    expect(PinGenerator::forLgu($this->lgu->fresh())->suggest($draft->load('barangay'))['pin'])->toBe('116-02-021-03-003');
});

it('lists retired PINs with what replaced them', function () {
    $old = pinParcel(['pin' => '137-14-021-01-001', 'geom' => ParcelFactory::rectangle(121.05, 14.6)]);
    $line = ['type' => 'LineString', 'coordinates' => [[121.05008, 14.5999], [121.05008, 14.6004]]];
    $this->actingAs($this->mapper)->postJson("/api/parcels/{$old->id}/split", ['line' => $line, 'version' => $old->version])->assertCreated();

    $this->actingAs($this->encoder)->getJson('/api/pins/retired')->assertOk()
        ->assertJsonPath('data.0.pin', '137-14-021-01-001')->assertJsonPath('data.0.kind', 'split')
        ->assertJsonCount(2, 'data.0.children');
});

<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\User;
use App\Support\Tenancy\CurrentLgu;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;

beforeEach(function () {
    config(['audit.console' => true]); // tests run from the console, where auditing is off
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->barangay = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['mapper' => Role::TaxMapper, 'encoder' => Role::Encoder, 'viewer' => Role::Viewer, 'assessor' => Role::Assessor] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id, 'name' => ucfirst($key).' Person']);
        $this->{$key}->setLguRole($role);
    }
});

it("shows who changed what and when, newest first, in people's terms", function () {
    $created = $this->actingAs($this->mapper)->postJson('/api/parcels', [
        'barangay_id' => $this->barangay->id, 'classification' => 'R', 'lot_no' => '5',
        'geometry' => ['type' => 'Polygon', 'coordinates' => [[[121.045, 14.6], [121.0452, 14.6], [121.0452, 14.6002], [121.045, 14.6002], [121.045, 14.6]]]],
    ])->assertCreated();
    $id = $created->json('data.id');
    $owner = Owner::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'name' => 'Rosa M. Bautista']);

    // Each real request starts fresh; in a test the auth guards would remember the first user.
    $this->app['auth']->forgetGuards();
    $this->actingAs($this->encoder)->patchJson("/api/parcels/{$id}", [
        'version' => 1, 'owner_id' => $owner->id, 'classification' => 'C', 'titled_area_sqm' => 480,
    ])->assertOk();

    $history = $this->actingAs($this->viewer)->getJson("/api/parcels/{$id}/history")->assertOk()->json('data');

    expect($history)->toHaveCount(2)
        ->and($history[0]['event'])->toBe('updated')
        ->and($history[0]['user']['name'])->toBe('Encoder Person')
        ->and(collect($history[0]['changes'])->keyBy('field')->map(fn ($c) => [$c['old'], $c['new']])->all())->toBe([
            'owner_id' => [null, 'Rosa M. Bautista'],
            'classification' => ['Residential (R)', 'Commercial (C)'],
            'titled_area_sqm' => [null, '480.00 m²'],
        ])
        ->and($history[1]['event'])->toBe('created')
        ->and($history[1]['user']['name'])->toBe('Mapper Person')
        ->and(collect($history[1]['changes'])->pluck('new', 'field')->only(['barangay_id', 'lot_no', 'geometry'])->all())
        ->toBe(['barangay_id' => 'Greenhills', 'lot_no' => '5', 'geometry' => 'drawn'])
        // Never IP addresses or browsers.
        ->and(json_encode($history))->not->toContain('127.0.0.1')->not->toContain('Symfony');
});

it('hides tax status changes from those who may not see tax status', function () {
    $parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id]);
    app(CurrentLgu::class)->set($this->lgu);
    $parcel->update(['tax_status' => 'delinquent']);
    $parcel->update(['lot_no' => '99', 'tax_status' => 'paid']);
    app(CurrentLgu::class)->clear();

    $forViewer = $this->actingAs($this->viewer)->getJson("/api/parcels/{$parcel->id}/history")->json('data');
    $forAssessor = $this->actingAs($this->assessor)->getJson("/api/parcels/{$parcel->id}/history")->json('data');

    expect(json_encode($forViewer))->not->toContain('elinquent')->not->toContain('Tax status')
        // The tax-only edit disappears for the viewer; the lot edit stays, without its tax part.
        ->and(collect($forViewer)->where('event', 'updated'))->toHaveCount(1)
        ->and(collect($forAssessor)->where('event', 'updated'))->toHaveCount(2)
        ->and(json_encode($forAssessor))->toContain('Delinquent');
});

it('pages through a long history', function () {
    $parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id]);
    app(CurrentLgu::class)->set($this->lgu);
    foreach (range(1, 7) as $n) {
        $parcel->update(['lot_no' => (string) $n]);
    }
    app(CurrentLgu::class)->clear();

    $first = $this->actingAs($this->viewer)->getJson("/api/parcels/{$parcel->id}/history?per_page=5")->assertJsonCount(5, 'data');
    expect($first->json('data.0.changes.0.new'))->toBe('7');
    $this->actingAs($this->viewer)->getJson("/api/parcels/{$parcel->id}/history?per_page=5&cursor=".$first->json('meta.next_cursor'))
        ->assertJsonCount(3, 'data');
});

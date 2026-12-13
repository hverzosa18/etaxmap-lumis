<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->encoder = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->encoder->setLguRole(Role::Encoder);
    $this->viewer = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->viewer->setLguRole(Role::Viewer);

    foreach (['Juan A. Dela Cruz', 'Maria B. Santos', 'Santos Realty Corp.', 'Pedro C. Reyes'] as $name) {
        Owner::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'name' => $name]);
    }
});

it('finds owners by part of the name and despite typos, best match first', function (string $term, string $first) {
    $this->actingAs($this->viewer)->getJson('/api/owners?q='.urlencode($term))
        ->assertOk()
        ->assertJsonPath('data.0.name', $first);
})->with([
    'surname' => ['dela cruz', 'Juan A. Dela Cruz'],
    'typo' => ['Dela Crus', 'Juan A. Dela Cruz'],
    'company' => ['santos realty', 'Santos Realty Corp.'],
    'any case' => ['PEDRO', 'Pedro C. Reyes'],
]);

it('creates an owner and warns about likely duplicates without blocking', function () {
    $this->actingAs($this->encoder)->postJson('/api/owners', [
        'kind' => 'individual', 'name' => 'Juan A. Dela Cruz Jr.', 'tin' => '123-456-789',
    ])->assertCreated()
        ->assertJsonPath('data.tin', '123-456-789')
        ->assertJsonPath('meta.possible_duplicates.0.name', 'Juan A. Dela Cruz');

    $this->actingAs($this->encoder)->getJson('/api/owners/similar?name=juan dela cruz')
        ->assertOk()->assertJsonCount(2, 'data');
});

it('keeps one owner per TIN in an LGU, however the TIN is typed', function () {
    $this->actingAs($this->encoder)->postJson('/api/owners', ['kind' => 'company', 'name' => 'ABC Holdings Inc.', 'tin' => '123456789000'])
        ->assertCreated()->assertJsonPath('data.tin', '123-456-789-000');

    $this->actingAs($this->encoder)->postJson('/api/owners', ['kind' => 'company', 'name' => 'Other Name Inc.', 'tin' => '123-456-789-000'])
        ->assertUnprocessable()->assertJsonValidationErrors('tin');
    $this->actingAs($this->encoder)->postJson('/api/owners', ['kind' => 'individual', 'name' => 'Bad Tin', 'tin' => '12345'])
        ->assertUnprocessable()->assertJsonValidationErrors('tin');
});

it('lets viewers look but not change owners', function () {
    $owner = Owner::first();
    $this->actingAs($this->viewer)->getJson("/api/owners/{$owner->id}")->assertOk();
    $this->actingAs($this->viewer)->postJson('/api/owners', ['kind' => 'individual', 'name' => 'X'])->assertForbidden();
    $this->actingAs($this->viewer)->patchJson("/api/owners/{$owner->id}", ['name' => 'X'])->assertForbidden();
});

it('only deletes owners with no parcels', function () {
    $owner = Owner::where('name', 'Pedro C. Reyes')->sole();
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => Barangay::first()->id, 'owner_id' => $owner->id]);

    $this->actingAs($this->encoder)->deleteJson("/api/owners/{$owner->id}")->assertUnprocessable();
    $lonely = Owner::where('name', 'Maria B. Santos')->sole();
    $this->actingAs($this->encoder)->deleteJson("/api/owners/{$lonely->id}")->assertNoContent();
});

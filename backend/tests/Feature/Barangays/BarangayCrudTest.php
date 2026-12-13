<?php

use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->admin = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->admin->setLguRole(Role::SystemAdmin);
    $this->encoder = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->encoder->setLguRole(Role::Encoder);
    $this->greenhills = $this->lgu->barangays()->where('name', 'Greenhills')->sole();
});

it('shows one barangay', function () {
    $this->actingAs($this->encoder)->getJson("/api/barangays/{$this->greenhills->id}")
        ->assertOk()->assertJsonPath('data.correspondence_code', '137405021');
});

it('lets a System Admin add and correct barangays', function () {
    $this->actingAs($this->admin)->postJson('/api/barangays', ['name' => 'New Barangay', 'psgc_code' => '1381400099'])
        ->assertCreated()->assertJsonPath('data.name', 'New Barangay');

    $this->actingAs($this->admin)->patchJson("/api/barangays/{$this->greenhills->id}", ['psgc_code' => '1381400021'])
        ->assertOk()->assertJsonPath('data.psgc_code', '1381400021');
});

it('rejects duplicate names and malformed codes', function () {
    $this->actingAs($this->admin)->postJson('/api/barangays', ['name' => 'Greenhills'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($this->admin)->patchJson("/api/barangays/{$this->greenhills->id}", ['psgc_code' => '12345'])
        ->assertUnprocessable()->assertJsonValidationErrors('psgc_code');
});

it('does not let other roles change barangays', function () {
    $this->actingAs($this->encoder)->postJson('/api/barangays', ['name' => 'Nope'])->assertForbidden();
    $this->actingAs($this->encoder)->patchJson("/api/barangays/{$this->greenhills->id}", ['name' => 'Nope'])->assertForbidden();
});

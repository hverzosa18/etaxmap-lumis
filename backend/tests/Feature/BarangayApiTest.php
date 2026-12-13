<?php

use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]));

it('lists the barangays of the user\'s own LGU', function () {
    $lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $user = User::factory()->create(['lgu_id' => $lgu->id]);
    $user->setLguRole(Role::Viewer);

    $this->actingAs($user)->getJson('/api/barangays')
        ->assertOk()
        ->assertJsonCount(21, 'data')
        ->assertJsonPath('data.0.name', 'Addition Hills')
        ->assertJsonPath('data.0.has_boundary', false);
});

it('never lists another LGU\'s barangays', function () {
    $other = Lgu::create(['name' => 'Other City', 'type' => 'Component city', 'region' => 'X', 'psgc_code' => '0000000000']);
    $other->barangays()->create(['name' => 'Elsewhere']);
    $user = User::factory()->create(['lgu_id' => $other->id]);
    $user->setLguRole(Role::Viewer);

    $this->actingAs($user)->getJson('/api/barangays')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Elsewhere');
});

it('requires sign-in', function () {
    $this->getJson('/api/barangays')->assertUnauthorized();
});

it('refuses a user with no role', function () {
    $lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $user = User::factory()->create(['lgu_id' => $lgu->id]);

    $this->actingAs($user)->getJson('/api/barangays')->assertForbidden();
});

it('serves barangay boundaries as GeoJSON for the map layer', function () {
    $lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $user = User::factory()->create(['lgu_id' => $lgu->id]);
    $user->setLguRole(Role::Viewer);
    DB::update(
        "update barangays set boundary = ST_Multi(ST_GeomFromText('POLYGON((121.04 14.6, 121.05 14.6, 121.05 14.61, 121.04 14.6))', 4326)) where name = 'Greenhills'"
    );

    $this->actingAs($user)->getJson('/api/barangays/boundaries')
        ->assertOk()
        ->assertJsonPath('type', 'FeatureCollection')
        ->assertJsonCount(1, 'features')
        ->assertJsonPath('features.0.properties.name', 'Greenhills')
        ->assertJsonPath('features.0.geometry.type', 'MultiPolygon');
});

<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
});

it('gives each role exactly the permissions in the matrix', function (Role $role) {
    $user = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $user->setLguRole($role);
    setPermissionsTeamId($this->lgu->id);

    foreach (Permission::cases() as $permission) {
        $expected = in_array($role, Permission::matrix()[$permission->value], true);
        expect($user->fresh()->can($permission->value))->toBe($expected, "{$role->value} → {$permission->value}");
    }
})->with(Role::cases());

it('gives the super admin every permission', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();

    foreach (Permission::cases() as $permission) {
        expect($admin->can($permission->value))->toBeTrue();
    }
});

it('does not carry a role into another LGU', function () {
    $user = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $user->setLguRole(Role::SystemAdmin);
    $other = Lgu::create(['name' => 'Other City', 'type' => 'Component city', 'region' => 'X', 'psgc_code' => '0000000000']);

    setPermissionsTeamId($other->id);
    expect($user->fresh()->can(Permission::ManageUsers->value))->toBeFalse();
});

it('lists the permissions of the signed-in user in /me', function () {
    $user = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $user->setLguRole(Role::Treasurer);

    $this->actingAs($user)->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.permissions', array_map(fn ($p) => $p->value, Permission::forRole(Role::Treasurer)));
});

<?php

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\AdminUsersSeeder;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    config(['seed.super_admin_password' => 'super-secret-1', 'seed.sanjuan_admin_password' => 'sanjuan-secret-1']);
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class, AdminUsersSeeder::class]);
});

it('seeds a super admin with no LGU', function () {
    $user = User::where('username', 'superadmin')->sole();

    expect($user->is_super_admin)->toBeTrue()
        ->and($user->lgu_id)->toBeNull()
        ->and(Hash::check('super-secret-1', $user->password))->toBeTrue();
});

it('seeds the San Juan City system admin', function () {
    $user = User::where('username', 'sanjuan.admin')->sole();

    expect($user->is_super_admin)->toBeFalse()
        ->and($user->lgu->psgc_code)->toBe(SanJuanCitySeeder::PSGC_CODE)
        ->and($user->lguRole())->toBe(Role::SystemAdmin)
        ->and(Hash::check('sanjuan-secret-1', $user->password))->toBeTrue();
});

it('keeps existing passwords when run again', function () {
    config(['seed.super_admin_password' => 'changed', 'seed.sanjuan_admin_password' => 'changed']);
    $this->seed(AdminUsersSeeder::class);

    expect(User::count())->toBe(2)
        ->and(Hash::check('super-secret-1', User::where('username', 'superadmin')->value('password')))->toBeTrue();
});

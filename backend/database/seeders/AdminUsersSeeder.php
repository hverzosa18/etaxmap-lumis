<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The platform super admin and the City of San Juan's system admin.
 *
 * Passwords come from SEED_SUPER_ADMIN_PASSWORD and SEED_SANJUAN_ADMIN_PASSWORD in
 * backend/.env, and are never committed. Outside local and testing, the seeder stops if they
 * are missing; locally it makes up a random one and prints it once.
 * Running it again keeps existing passwords.
 */
class AdminUsersSeeder extends Seeder
{
    public function run(): void
    {
        $superAdmin = $this->user(
            username: 'superadmin',
            name: 'Super Administrator',
            password: config('seed.super_admin_password'),
            passwordVariable: 'SEED_SUPER_ADMIN_PASSWORD',
        );
        $superAdmin->forceFill(['lgu_id' => null, 'is_super_admin' => true])->save();

        $sanJuan = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->firstOrFail();
        $admin = $this->user(
            username: 'sanjuan.admin',
            name: 'San Juan City System Admin',
            password: config('seed.sanjuan_admin_password'),
            passwordVariable: 'SEED_SANJUAN_ADMIN_PASSWORD',
        );
        $admin->forceFill(['lgu_id' => $sanJuan->id, 'is_super_admin' => false])->save();
        $admin->setLguRole(Role::SystemAdmin);
    }

    private function user(string $username, string $name, mixed $password, string $passwordVariable): User
    {
        $existing = User::where('username', $username)->first();
        if ($existing) {
            $existing->update(['name' => $name, 'is_active' => true]);

            return $existing;
        }

        if (! is_string($password) || $password === '') {
            if (! app()->environment('local', 'testing')) {
                throw new RuntimeException("Set {$passwordVariable} in backend/.env before seeding {$username}.");
            }
            $password = Str::password(16, symbols: false);
            $this->command?->warn("{$username}: no {$passwordVariable} set, generated password: {$password}");
        }

        return User::create([
            'username' => $username,
            'name' => $name,
            'password' => $password,
            'is_active' => true,
        ]);
    }
}

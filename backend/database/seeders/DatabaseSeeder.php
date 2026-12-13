<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with reference data only (no fictional records).
     */
    public function run(): void
    {
        $this->call([
            RolesSeeder::class,
            SanJuanCitySeeder::class,
            AdminUsersSeeder::class,
        ]);
    }
}

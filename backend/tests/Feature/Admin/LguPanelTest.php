<?php

use App\Enums\Role;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Lgus\Pages\CreateLgu;
use App\Filament\Resources\Lgus\Pages\ListLgus;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->superAdmin = User::factory()->create(['username' => 'root', 'password' => 'correct-horse']);
    $this->superAdmin->forceFill(['is_super_admin' => true])->save();
});

it('lets the super admin list LGUs', function () {
    $this->actingAs($this->superAdmin)->get('/admin/lgus')->assertOk()->assertSee('City of San Juan');
});

it('keeps LGU staff, even System Admins, out of the admin panel', function () {
    $lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $admin = User::factory()->create(['lgu_id' => $lgu->id]);
    $admin->setLguRole(Role::SystemAdmin);

    $this->actingAs($admin)->get('/admin/lgus')->assertForbidden();
});

it('sends guests to the admin sign-in page', function () {
    $this->get('/admin/lgus')->assertRedirect('/admin/login');
});

it('signs the super admin in with a username', function () {
    Livewire::test(Login::class)
        ->fillForm(['username' => 'root', 'password' => 'correct-horse'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($this->superAdmin);
});

it('creates an LGU', function () {
    $this->actingAs($this->superAdmin);

    Livewire::test(CreateLgu::class)
        ->fillForm([
            'name' => 'Municipality of Testville',
            'type' => 'Municipality',
            'region' => 'Region IV-A (CALABARZON)',
            'province' => 'Rizal',
            'psgc_code' => '0405899000',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Lgu::where('psgc_code', '0405899000')->value('name'))->toBe('Municipality of Testville');
});

it('rejects a duplicate PSGC code', function () {
    $this->actingAs($this->superAdmin);

    Livewire::test(CreateLgu::class)
        ->fillForm(['name' => 'Copy', 'type' => 'Municipality', 'region' => 'NCR', 'psgc_code' => SanJuanCitySeeder::PSGC_CODE])
        ->call('create')
        ->assertHasFormErrors(['psgc_code' => 'unique']);
});

it('shows barangay counts in the LGU list', function () {
    $this->actingAs($this->superAdmin);

    Livewire::test(ListLgus::class)
        ->assertCanSeeTableRecords(Lgu::all())
        ->assertTableColumnStateSet('barangays_count', 21, Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole());
});

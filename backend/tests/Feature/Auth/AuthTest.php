<?php

use App\Enums\Role;
use App\Http\Controllers\Auth\AuthController;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    // Requests from the SPA's origin get a session (Sanctum stateful domains).
    $this->withHeader('Referer', 'http://localhost:5173/login');
});

function lguUser(Lgu $lgu, array $attributes = []): User
{
    $user = User::factory()->create(['lgu_id' => $lgu->id, 'username' => 'jdc', 'password' => 'correct-horse', ...$attributes]);
    $user->setLguRole(Role::Assessor);

    return $user;
}

it('signs in with username and password and returns the user, role and LGU', function () {
    lguUser($this->lgu);

    $this->postJson('/api/auth/login', ['username' => 'jdc', 'password' => 'correct-horse'])
        ->assertOk()
        ->assertJsonPath('data.username', 'jdc')
        ->assertJsonPath('data.role', 'assessor')
        ->assertJsonPath('data.role_label', 'Assessor')
        ->assertJsonPath('data.lgu.name', 'City of San Juan');

    $this->assertAuthenticated('web');
    expect(User::where('username', 'jdc')->value('last_login_at'))->not->toBeNull();
});

it('rejects a wrong password', function () {
    lguUser($this->lgu);

    $this->postJson('/api/auth/login', ['username' => 'jdc', 'password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('username');

    $this->assertGuest('web');
});

it('rejects a deactivated account', function () {
    lguUser($this->lgu, ['is_active' => false]);

    $this->postJson('/api/auth/login', ['username' => 'jdc', 'password' => 'correct-horse'])
        ->assertUnprocessable();

    $this->assertGuest('web');
});

it('locks the username out after repeated failures', function () {
    lguUser($this->lgu);

    foreach (range(1, AuthController::MAX_ATTEMPTS) as $_) {
        $this->postJson('/api/auth/login', ['username' => 'jdc', 'password' => 'wrong'])->assertUnprocessable();
    }

    $this->postJson('/api/auth/login', ['username' => 'jdc', 'password' => 'correct-horse'])
        ->assertStatus(429)
        ->assertJsonValidationErrors('username');
});

it('returns 401 from /me for guests', function () {
    $this->getJson('/api/auth/me')->assertUnauthorized();
});

it('returns the signed-in user from /me', function () {
    $user = lguUser($this->lgu);

    $this->actingAs($user)->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.lgu.psgc_code', SanJuanCitySeeder::PSGC_CODE);
});

it('ends the session of a user who has been deactivated', function () {
    $user = lguUser($this->lgu, ['is_active' => false]);

    $this->actingAs($user)->getJson('/api/auth/me')->assertUnauthorized();
});

it('signs out', function () {
    $user = lguUser($this->lgu);

    $this->actingAs($user)->postJson('/api/auth/logout')->assertNoContent();
    $this->assertGuest('web');
});

it('shows a super admin with no LGU', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['is_super_admin' => true])->save();

    $this->actingAs($admin)->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.is_super_admin', true)
        ->assertJsonPath('data.role_label', 'Super Admin')
        ->assertJsonPath('data.lgu', null);
});

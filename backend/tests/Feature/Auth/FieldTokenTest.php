<?php

use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
});

function fieldUser(Lgu $lgu, Role $role): User
{
    $user = User::factory()->create(['lgu_id' => $lgu->id, 'username' => 'field1', 'password' => 'correct-horse']);
    $user->setLguRole($role);

    return $user;
}

it('issues a field token to field staff', function () {
    fieldUser($this->lgu, Role::FieldStaff);

    $token = $this->postJson('/api/auth/tokens', ['username' => 'field1', 'password' => 'correct-horse', 'device_name' => 'Tablet 3'])
        ->assertCreated()
        ->assertJsonPath('user.role', 'field_staff')
        ->json('token');

    expect(PersonalAccessToken::findToken($token)->abilities)->toBe(['field']);

    $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.username', 'field1');
});

it('refuses a token to roles that do not collect field data', function () {
    fieldUser($this->lgu, Role::Treasurer);

    $this->postJson('/api/auth/tokens', ['username' => 'field1', 'password' => 'correct-horse', 'device_name' => 'Tablet'])
        ->assertForbidden();
    expect(PersonalAccessToken::count())->toBe(0);
});

it('refuses a wrong password', function () {
    fieldUser($this->lgu, Role::FieldStaff);

    $this->postJson('/api/auth/tokens', ['username' => 'field1', 'password' => 'nope', 'device_name' => 'Tablet'])
        ->assertUnprocessable();
});

it('revokes the current token', function () {
    $user = fieldUser($this->lgu, Role::FieldStaff);
    $token = $user->createToken('Tablet', ['field'])->plainTextToken;

    $this->withToken($token)->deleteJson('/api/auth/tokens/current')->assertNoContent();
    expect(PersonalAccessToken::count())->toBe(0);
});

<?php

use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\Hash;
use OwenIt\Auditing\Models\Audit;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->admin = User::factory()->create(['lgu_id' => $this->lgu->id, 'name' => 'Admin One']);
    $this->admin->setLguRole(Role::SystemAdmin);
    $this->encoder = User::factory()->create(['lgu_id' => $this->lgu->id, 'name' => 'Encoder One']);
    $this->encoder->setLguRole(Role::Encoder);
});

const GOOD_PASSWORD = 'Assessor2027x';

it('lists the LGU\'s users with their roles, without super admins', function () {
    User::factory()->create(['is_super_admin' => true, 'lgu_id' => null]);

    $this->actingAs($this->admin)->getJson('/api/users')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'Admin One')
        ->assertJsonPath('data.0.role_label', 'System Admin')
        ->assertJsonPath('data.1.role', 'encoder')
        ->assertJsonCount(count(Role::cases()), 'roles');
});

it('creates a user in the admin\'s LGU with a role, and audits it', function () {
    $this->actingAs($this->admin)->postJson('/api/users', [
        'name' => 'Maria Santos', 'username' => 'msantos', 'email' => 'msantos@example.test',
        'role' => 'appraiser', 'password' => GOOD_PASSWORD,
    ])->assertCreated()->assertJsonPath('data.role', 'appraiser');

    $user = User::where('username', 'msantos')->sole();
    expect($user->lgu_id)->toBe($this->lgu->id)
        ->and($user->is_super_admin)->toBeFalse()
        ->and($user->lguRole())->toBe(Role::Appraiser)
        ->and(Hash::check(GOOD_PASSWORD, $user->password))->toBeTrue()
        ->and(Audit::where('event', 'role_changed')->where('auditable_id', $user->id)->exists())->toBeTrue();
    expect(auth()->guard('web')->validate(['username' => 'msantos', 'password' => GOOD_PASSWORD]))->toBeTrue();
});

it('validates new users', function (array $input, string $field) {
    $this->actingAs($this->admin)->postJson('/api/users', array_merge([
        'name' => 'X', 'username' => 'xuser', 'email' => 'x@example.test', 'role' => 'viewer', 'password' => GOOD_PASSWORD,
    ], $input))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'weak password' => [['password' => 'password'], 'password'],
    'username with spaces' => [['username' => 'Juan Dela Cruz'], 'username'],
    'unknown role' => [['role' => 'super_admin'], 'role'],
    'taken username' => [fn () => ['username' => User::first()->username], 'username'],
]);

it('reports usernames taken in another LGU, which the admin cannot see', function () {
    $other = Lgu::create(['name' => 'Testville', 'type' => 'Municipality', 'region' => 'IV-A', 'psgc_code' => '0405899000']);
    User::factory()->create(['lgu_id' => $other->id, 'username' => 'jdelacruz']);

    $this->actingAs($this->admin)->postJson('/api/users', [
        'name' => 'J', 'username' => 'jdelacruz', 'email' => 'j2@example.test', 'role' => 'viewer', 'password' => GOOD_PASSWORD,
    ])->assertUnprocessable()->assertJsonValidationErrors('username');
});

it('changes roles and deactivates users, who are then signed out', function () {
    $this->actingAs($this->admin)->patchJson("/api/users/{$this->encoder->id}", ['role' => 'tax_mapper'])
        ->assertOk()->assertJsonPath('data.role', 'tax_mapper');
    $this->encoder->createToken('field');

    $this->actingAs($this->admin)->patchJson("/api/users/{$this->encoder->id}", ['is_active' => false])
        ->assertOk()->assertJsonPath('data.is_active', false);

    expect($this->encoder->tokens()->count())->toBe(0);
    $this->actingAs($this->encoder->fresh())->getJson('/api/auth/me')->assertUnauthorized();
});

it('stops an admin locking themselves or the LGU out', function () {
    $this->actingAs($this->admin)->patchJson("/api/users/{$this->admin->id}", ['is_active' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('user');
    $this->actingAs($this->admin)->patchJson("/api/users/{$this->admin->id}", ['role' => 'viewer'])
        ->assertUnprocessable()->assertJsonValidationErrors('user');

    // A second admin may demote the first, but not the last one standing.
    $second = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $second->setLguRole(Role::SystemAdmin);
    $this->actingAs($second)->patchJson("/api/users/{$this->admin->id}", ['role' => 'assessor'])->assertOk();
    $this->actingAs($second)->patchJson("/api/users/{$second->id}", ['role' => 'assessor'])->assertUnprocessable();
});

it('resets a password and revokes field tokens', function () {
    $this->encoder->createToken('field');

    $this->actingAs($this->admin)->putJson("/api/users/{$this->encoder->id}/password", ['password' => GOOD_PASSWORD])->assertOk();

    expect(Hash::check(GOOD_PASSWORD, $this->encoder->fresh()->password))->toBeTrue()
        ->and($this->encoder->tokens()->count())->toBe(0);
});

it('keeps user management to System Admins', function () {
    $this->actingAs($this->encoder)->getJson('/api/users')->assertForbidden();
    $this->actingAs($this->encoder)->patchJson("/api/users/{$this->admin->id}", ['role' => 'viewer'])->assertForbidden();
});

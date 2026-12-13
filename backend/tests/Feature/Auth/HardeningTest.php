<?php

use App\Enums\Role;
use App\Http\Controllers\Auth\AuthController;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;

/* Plan Day 28: rate limits and running behind the production proxies. */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->withHeader('Referer', 'http://localhost:5173/login');
    $this->user = User::factory()->create(['lgu_id' => $this->lgu->id, 'username' => 'msantos', 'password' => 'correct-horse']);
    $this->user->setLguRole(Role::Viewer);
});

/** A request arriving the way production sends it: from the proxy, for a visitor at $ip. */
function viaProxy(string $ip): array
{
    return ['REMOTE_ADDR' => '172.18.0.5', 'HTTP_X_FORWARDED_FOR' => $ip, 'HTTP_X_FORWARDED_PROTO' => 'https'];
}

it('limits how often the API can be called', function () {
    RateLimiter::for('api', fn ($request) => Limit::perMinute(3)->by($request->user()?->id ?: $request->ip()));

    foreach (range(1, 3) as $_) {
        $this->actingAs($this->user)->getJson('/api/barangays')->assertOk();
    }
    $this->actingAs($this->user)->getJson('/api/barangays')->assertTooManyRequests();
});

it('locks out the visitor who failed, not everyone behind the proxy', function () {
    foreach (range(1, AuthController::MAX_ATTEMPTS) as $_) {
        $this->withServerVariables(viaProxy('203.0.113.9'))
            ->postJson('/api/auth/login', ['username' => 'msantos', 'password' => 'wrong'])->assertUnprocessable();
    }
    $this->withServerVariables(viaProxy('203.0.113.9'))
        ->postJson('/api/auth/login', ['username' => 'msantos', 'password' => 'correct-horse'])->assertTooManyRequests();

    // The same account from another office's address can still sign in.
    $this->withServerVariables(viaProxy('198.51.100.20'))
        ->postJson('/api/auth/login', ['username' => 'msantos', 'password' => 'correct-horse'])->assertOk();
});

it('ignores a forwarded address that does not come from our proxies', function () {
    foreach (range(1, AuthController::MAX_ATTEMPTS) as $n) {
        // An attacker on the internet rotating fake X-Forwarded-For values stays one IP.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.66', 'HTTP_X_FORWARDED_FOR' => "10.9.9.{$n}"])
            ->postJson('/api/auth/login', ['username' => 'msantos', 'password' => 'wrong']);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.66', 'HTTP_X_FORWARDED_FOR' => '10.9.9.99'])
        ->postJson('/api/auth/login', ['username' => 'msantos', 'password' => 'correct-horse'])->assertTooManyRequests();
});

it('sends session cookies only over HTTPS outside development', function () {
    // config/session.php reads APP_ENV when loaded; check each environment's default.
    $defaults = [];
    foreach (['production', 'staging', 'local', 'testing'] as $env) {
        putenv("APP_ENV={$env}");
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $env;
        $defaults[$env] = (require base_path('config/session.php'))['secure'];
    }
    putenv('APP_ENV=testing');
    $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';

    expect($defaults)->toBe(['production' => true, 'staging' => true, 'local' => false, 'testing' => false]);
});

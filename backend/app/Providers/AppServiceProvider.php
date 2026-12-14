<?php

namespace App\Providers;

use App\Domain\Gis\ParcelTiles;
use App\Models\User;
use App\Support\Tenancy\CurrentLgu;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentLgu::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The platform super admin passes every authorization check (ADR 0003).
        Gate::before(fn (User $user) => $user->is_super_admin ? true : null);

        // Passwords set for LGU staff (plan Day 15).
        Password::defaults(fn () => Password::min(10)->letters()->mixedCase()->numbers());

        // Every API call (plan Day 28): per signed-in user, else per IP address. Generous enough
        // for panning the tax map all day; it stops scripts hammering the API. Sign-in has its
        // own stricter lockout (AuthController).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));
        // Map tiles (plan Days 48-49): one pan fetches dozens, so they have their own allowance.
        RateLimiter::for('tiles', fn (Request $request) => Limit::perMinute(3000)->by($request->user()?->id ?: $request->ip()));
        // Printed map sheets (plan Day 51) each take a few seconds of Chromium time.
        RateLimiter::for('prints', fn (Request $request) => Limit::perMinute(12)->by($request->user()?->id ?: $request->ip()));

        // Parcel vector tiles are rebuilt after any parcel change (plan Day 49).
        ParcelTiles::watch();
    }
}

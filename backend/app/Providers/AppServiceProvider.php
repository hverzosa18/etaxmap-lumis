<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Tenancy\CurrentLgu;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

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
    }
}

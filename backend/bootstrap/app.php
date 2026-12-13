<?php

use App\Http\Middleware\ResolveLgu;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA auth: the Vue app signs in with a session cookie + CSRF token.
        $middleware->statefulApi();
        $middleware->throttleApi();

        // Behind Caddy and Nginx every request reaches PHP from a proxy on Docker's private
        // network. Trusting those addresses (only) gives Laravel the visitor's real IP, which
        // the sign-in lockout and rate limits key on, and the https scheme for links.
        $middleware->trustProxies(at: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.1']);

        // Resolve the user's LGU before route-model binding, so {barangay} and the like are
        // looked up under row-level security: another LGU's record is simply not found.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveLgu::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

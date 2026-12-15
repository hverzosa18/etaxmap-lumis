<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Integration keys (plan Day 69) are API tokens that only work for their integration: a BPLS key
 * can sync businesses and nothing else, even though it belongs to the System Admin who made it.
 */
class RestrictIntegrationKeys
{
    /** Token abilities that mark an integration key, and the route names each may use. */
    public const KEYS = ['bpls:sync' => 'integrations.bpls.'];

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            foreach (self::KEYS as $ability => $routes) {
                if (in_array($ability, $token->abilities ?? [], true)) {
                    abort_unless(str_starts_with((string) $request->route()?->getName(), $routes), 403, 'This key only works for its integration.');
                }
            }
        }

        return $next($request);
    }
}

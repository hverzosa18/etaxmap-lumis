<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out deactivated users, and scopes role and permission checks to the signed-in
 * user's LGU (spatie teams mode).
 */
class SetPermissionsTeam
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && ! $user->is_active) {
            Auth::guard('web')->logout();
            abort(401, 'This account is deactivated.');
        }
        if ($user instanceof User && $user->lgu_id !== null) {
            setPermissionsTeamId($user->lgu_id);
        }

        return $next($request);
    }
}

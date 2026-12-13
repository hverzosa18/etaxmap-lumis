<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Tenancy\CurrentLgu;
use App\Support\Tenancy\RowLevelSecurity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Sets the request's LGU from the signed-in user (after auth:sanctum):
 * - signs out deactivated users;
 * - fills CurrentLgu, used by the BelongsToLgu global scope;
 * - scopes spatie roles and permissions to the LGU (teams mode);
 * - switches the database connection to the non-owner role with app.lgu_id set, so
 *   Postgres row-level security hides every other LGU's rows.
 */
class ResolveLgu
{
    public function __construct(private CurrentLgu $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $user->is_active) {
            Auth::guard('web')->logout();
            abort(401, 'This account is deactivated.');
        }

        $this->current->set($user->lgu);
        setPermissionsTeamId($user->lgu_id);
        RowLevelSecurity::actAs($user->lgu_id, bypass: $user->is_super_admin);

        try {
            return $next($request);
        } finally {
            try {
                RowLevelSecurity::reset();
            } catch (Throwable) {
                // The connection is closed at the end of the request anyway.
            }
            $this->current->clear();
        }
    }
}

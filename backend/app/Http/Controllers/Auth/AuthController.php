<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sanctum SPA sign-in for the Vue app: a session cookie plus CSRF token, on the same origin.
 * The client first calls GET /sanctum/csrf-cookie.
 */
class AuthController extends Controller
{
    /** Failed attempts allowed per username and IP address before a lockout. */
    public const MAX_ATTEMPTS = 5;

    /** Lockout length in seconds. */
    public const LOCKOUT_SECONDS = 300;

    public function login(Request $request): UserResource
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $user = $this->authenticate($request, $credentials['username'], $credentials['password']);
        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return new UserResource($user->load('lgu'));
    }

    /**
     * Issues an API token for the field app (PWA). Only users allowed to collect field data
     * get one, with the 'field' ability.
     */
    public function issueToken(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
        ]);

        $user = $this->authenticate($request, $credentials['username'], $credentials['password']);

        setPermissionsTeamId($user->lgu_id);
        if (! $user->can(Permission::CollectFieldData->value)) {
            abort(403, 'This account is not allowed to use the field app.');
        }

        $token = $user->createToken($credentials['device_name'], ['field'], now()->addDays(30));

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'user' => new UserResource($user->load('lgu')),
        ], 201);
    }

    /** Revokes the token used for this request (field app sign-out). */
    public function revokeToken(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        // Session (cookie) requests carry a TransientToken, which has nothing to revoke.
        if ($token instanceof PersonalAccessToken) { // @phpstan-ignore instanceof.alwaysTrue
            $token->delete();
        }

        return response()->json(null, 204);
    }

    /**
     * Checks a username and password, with a lockout after repeated failures per username
     * and IP address. Deactivated accounts fail like a wrong password.
     */
    private function authenticate(Request $request, string $username, string $password): User
    {
        $key = 'login:'.Str::lower($username).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages([
                'username' => "Too many failed sign-in attempts. Try again in {$minutes} minute(s).",
            ])->status(429);
        }

        $user = User::where('username', $username)->where('is_active', true)->first();

        // Check a hash even for unknown usernames, so response times don't reveal which exist.
        $valid = Hash::check($password, $user->password ?? Hash::make(Str::random(32)));
        if (! $user || ! $valid) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);
            throw ValidationException::withMessages([
                'username' => 'The username or password is incorrect, or the account is deactivated.',
            ]);
        }

        RateLimiter::clear($key);
        $user->forceFill(['last_login_at' => now()])->save();

        return $user;
    }

    public function me(Request $request): UserResource
    {
        /** @var User $user */
        $user = $request->user();

        return new UserResource($user->load('lgu'));
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(null, 204);
    }
}

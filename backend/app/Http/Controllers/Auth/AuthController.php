<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

        $key = 'login:'.Str::lower($credentials['username']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages([
                'username' => "Too many failed sign-in attempts. Try again in {$minutes} minute(s).",
            ])->status(429);
        }

        $attempt = [
            'username' => $credentials['username'],
            'password' => $credentials['password'],
            'is_active' => true,
        ];

        if (! Auth::guard('web')->attempt($attempt, $request->boolean('remember'))) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);
            throw ValidationException::withMessages([
                'username' => 'The username or password is incorrect, or the account is deactivated.',
            ]);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $user->forceFill(['last_login_at' => now()])->save();

        return new UserResource($user->load('lgu'));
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

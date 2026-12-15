<?php

namespace App\Http\Controllers\Lgu;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Integration keys (plan Day 69): System Admins make a key for the LGU's BPLS to send businesses
 * with. The key is shown once; it works only for the BPLS sync (RestrictIntegrationKeys).
 */
class IntegrationKeyController extends Controller
{
    public const ABILITY = 'bpls:sync';

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $keys = PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', User::where('lgu_id', $request->user()?->lgu_id)->select('id'))
            ->whereJsonContains('abilities', self::ABILITY)
            ->orderByDesc('id')->get();
        $names = User::whereIn('id', $keys->pluck('tokenable_id'))->pluck('name', 'id');

        return response()->json(['data' => $keys->map(fn (PersonalAccessToken $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'made_by' => $names[$t->tokenable_id] ?? null,
            'created_at' => $t->created_at?->toIso8601String(),
            'last_used_at' => $t->last_used_at?->toIso8601String(),
            'expires_at' => $t->expires_at?->toIso8601String(),
        ])->values()]);
    }

    /** POST {name, expires_in_days?}: the key itself is in the response, and nowhere else. */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:730']]);
        /** @var User $user */
        $user = $request->user();
        $days = $data['expires_in_days'] ?? 365;
        $token = $user->createToken($data['name'], [self::ABILITY], now()->addDays($days));

        return response()->json(['data' => [
            'id' => $token->accessToken->id,
            'name' => $data['name'],
            'key' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
        ]], 201);
    }

    public function destroy(Request $request, int $key): JsonResponse
    {
        $this->authorizeAdmin($request);
        $token = PersonalAccessToken::whereKey($key)->whereJsonContains('abilities', self::ABILITY)->first();
        $owner = $token?->tokenable;
        abort_unless($token && $owner instanceof User && $owner->lgu_id === $request->user()?->lgu_id, 404);
        $token->delete();

        return response()->json(null, 204);
    }

    private function authorizeAdmin(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->lgu_id !== null && $user->can(Permission::ManageLguSettings->value), 403);
        // An integration key cannot make or see other keys.
        abort_if($request->bearerToken() !== null && ! $user->currentAccessToken()->can('*'), 403);
    }
}

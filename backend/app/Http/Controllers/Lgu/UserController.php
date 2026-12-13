<?php

namespace App\Http\Controllers\Lgu;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Models\Audit;

/**
 * User management for a System Admin's own LGU (plan Day 15). Row-level security already
 * hides other LGUs' users; the policy also keeps platform super admins out of reach.
 */
class UserController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', User::class);

        $users = User::query()->where('is_super_admin', false)->whereNotNull('lgu_id')
            ->with('roles')->orderByDesc('is_active')->orderBy('name')->get();

        return response()->json([
            'data' => $users->map(fn (User $u) => $this->present($u)),
            'roles' => collect(Role::cases())->map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', User::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', new Enum(Role::class)],
            'password' => ['required', 'string', Password::defaults()],
        ], ['username.regex' => 'Use lower-case letters, numbers, dots, dashes or underscores only.']);

        /** @var User $admin */
        $admin = $request->user();
        $user = $this->guardUnique(fn () => DB::transaction(function () use ($data, $admin) {
            $user = User::create([
                'lgu_id' => $admin->lgu_id,
                'name' => $data['name'],
                'username' => $data['username'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
            ]);
            $user->setLguRole(Role::from($data['role']));
            $this->auditRole($user, null, $data['role']);

            return $user;
        }));

        return response()->json(['data' => $this->present($user->load('roles'))], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        Gate::authorize('update', $user);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['sometimes', new Enum(Role::class)],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $self = $request->user()?->is($user);
        $oldRole = $user->lguRole();
        $newRole = isset($data['role']) ? Role::from($data['role']) : $oldRole;
        $deactivating = ($data['is_active'] ?? true) === false && $user->is_active;
        $leavesAdmin = $oldRole === Role::SystemAdmin && ($newRole !== Role::SystemAdmin || $deactivating);

        if ($self && ($leavesAdmin || $deactivating)) {
            throw ValidationException::withMessages(['user' => 'You cannot remove your own System Admin role or deactivate yourself. Ask another System Admin.']);
        }
        if ($leavesAdmin && $this->activeAdmins() <= 1) {
            throw ValidationException::withMessages(['user' => 'This is the last active System Admin. Make someone else a System Admin first.']);
        }

        $this->guardUnique(fn () => DB::transaction(function () use ($user, $data, $oldRole, $newRole, $deactivating) {
            $user->update(array_intersect_key($data, array_flip(['name', 'email', 'is_active'])));
            if ($newRole !== $oldRole && $newRole !== null) {
                $user->setLguRole($newRole);
                $this->auditRole($user, $oldRole?->value, $newRole->value);
            }
            if ($deactivating) {
                $this->signOutEverywhere($user);
            }
        }));

        return response()->json(['data' => $this->present($user->fresh()?->load('roles') ?? $user)]);
    }

    /** Sets a new password chosen by the admin and signs the user out of every device. */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        Gate::authorize('update', $user);
        $data = $request->validate(['password' => ['required', 'string', Password::defaults()]]);

        $user->forceFill(['password' => Hash::make($data['password']), 'remember_token' => null])->save();
        $this->signOutEverywhere($user);

        return response()->json(['data' => $this->present($user->load('roles'))]);
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        $role = Role::tryFrom((string) $user->getRoleNames()->first());

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'role' => $role?->value,
            'role_label' => $role?->label(),
            'is_active' => $user->is_active,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }

    private function activeAdmins(): int
    {
        return User::query()->where('is_active', true)->where('is_super_admin', false)
            ->whereHas('roles', fn ($q) => $q->where('name', Role::SystemAdmin->value))->count();
    }

    private function signOutEverywhere(User $user): void
    {
        // Field app tokens are revoked now. Browser sessions end at their next request:
        // ResolveLgu signs out inactive accounts, and Sanctum's AuthenticateSession ends any
        // session whose password has changed.
        $user->tokens()->delete();
    }

    /** Spatie role changes are not model attributes, so the audit trail records them here. */
    private function auditRole(User $user, ?string $old, string $new): void
    {
        $request = request();
        Audit::create([
            'lgu_id' => $user->lgu_id,
            'user_type' => User::class,
            'user_id' => $request->user()?->id,
            'event' => 'role_changed',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'old_values' => ['role' => $old],
            'new_values' => ['role' => $new],
            'url' => $request->fullUrl(),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1023),
        ]);
    }

    /**
     * Usernames and emails are unique across all LGUs, but row-level security hides other
     * LGUs' users from the validator. The database constraint has the final say.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guardUnique(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException $e) {
            $field = str_contains($e->getMessage(), 'username') ? 'username' : 'email';
            throw ValidationException::withMessages([$field => "This {$field} is already in use."]);
        }
    }
}

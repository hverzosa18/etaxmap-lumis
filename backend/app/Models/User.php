<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Concerns\Audited;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property Carbon|null $last_login_at
 */
#[Fillable(['lgu_id', 'name', 'username', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements Auditable, FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use Audited, HasApiTokens, HasFactory, HasRoles, Notifiable;

    /**
     * Sign-in bookkeeping is not worth an audit row.
     *
     * @var list<string>
     */
    protected array $auditExclude = ['last_login_at', 'remember_token'];

    /** Same defaults as the database, so new models agree with stored ones. */
    protected $attributes = [
        'is_super_admin' => false,
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** Only active platform super admins may use the admin panel (/admin). */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_super_admin && $this->is_active;
    }

    /** @return BelongsTo<Lgu, $this> */
    public function lgu(): BelongsTo
    {
        return $this->belongsTo(Lgu::class);
    }

    /** The user's role in their own LGU, or null (super admins and users without a role). */
    public function lguRole(): ?Role
    {
        if ($this->lgu_id === null) {
            return null;
        }

        $previous = getPermissionsTeamId();
        setPermissionsTeamId($this->lgu_id);
        $this->unsetRelation('roles');
        $name = $this->roles()->value('name');
        setPermissionsTeamId($previous);

        return is_string($name) ? Role::tryFrom($name) : null;
    }

    /**
     * Permission names the user holds in their LGU (every permission for a super admin).
     *
     * @return list<string>
     */
    public function lguPermissions(): array
    {
        if ($this->is_super_admin) {
            return array_map(fn (Permission $p) => $p->value, Permission::cases());
        }
        $role = $this->lguRole();

        return $role ? array_map(fn (Permission $p) => $p->value, Permission::forRole($role)) : [];
    }

    /** Gives the user exactly one role in their LGU, replacing any other. */
    public function setLguRole(Role $role): void
    {
        $previous = getPermissionsTeamId();
        setPermissionsTeamId($this->lgu_id);
        $this->unsetRelation('roles');
        $this->syncRoles([$role->value]);
        setPermissionsTeamId($previous);
    }
}

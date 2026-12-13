<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['lgu_id', 'name', 'username', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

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

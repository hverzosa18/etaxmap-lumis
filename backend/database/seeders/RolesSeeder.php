<?php

namespace Database\Seeders;

use App\Enums\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the LGU roles (ADR 0003) once, shared by every LGU: a role is global and a user
 * holds it within their own LGU. Permissions per role are added with the Policies.
 */
class RolesSeeder extends Seeder
{
    public function run(): void
    {
        $previous = getPermissionsTeamId();
        setPermissionsTeamId(null);

        foreach (Role::cases() as $role) {
            RoleModel::findOrCreate($role->value, 'web');
        }

        setPermissionsTeamId($previous);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}

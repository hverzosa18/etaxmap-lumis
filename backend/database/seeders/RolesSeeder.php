<?php

namespace Database\Seeders;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Writes the role × action matrix (App\Enums\Permission::matrix) to the database. Roles and
 * permissions are global and shared by every LGU; a user holds a role within their own LGU.
 * Safe to run again: it brings every role's permissions in line with the matrix.
 */
class RolesSeeder extends Seeder
{
    public function run(): void
    {
        $previous = getPermissionsTeamId();
        setPermissionsTeamId(null);

        foreach (Permission::cases() as $permission) {
            PermissionModel::findOrCreate($permission->value, 'web');
        }

        foreach (Role::cases() as $role) {
            RoleModel::findOrCreate($role->value, 'web')
                ->syncPermissions(array_map(fn (Permission $p) => $p->value, Permission::forRole($role)));
        }

        setPermissionsTeamId($previous);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}

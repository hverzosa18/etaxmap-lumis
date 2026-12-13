<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Lgu;
use App\Models\User;

/** Only super admins (via Gate::before) list, create or delete LGUs. */
class LguPolicy
{
    public function viewAny(User $user): bool
    {
        return false;
    }

    public function view(User $user, Lgu $lgu): bool
    {
        return $user->lgu_id === $lgu->id;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Lgu $lgu): bool
    {
        return $user->lgu_id === $lgu->id && $user->can(Permission::ManageLguSettings->value);
    }

    public function delete(User $user, Lgu $lgu): bool
    {
        return false;
    }
}

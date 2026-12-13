<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/** System Admins manage the users of their own LGU; nobody else's, and never super admins. */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ManageUsers->value);
    }

    public function view(User $user, User $model): bool
    {
        return $user->is($model) || $this->manages($user, $model);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::ManageUsers->value);
    }

    public function update(User $user, User $model): bool
    {
        return $this->manages($user, $model);
    }

    public function delete(User $user, User $model): bool
    {
        return $this->manages($user, $model) && ! $user->is($model);
    }

    private function manages(User $user, User $model): bool
    {
        return ! $model->is_super_admin
            && $model->lgu_id !== null
            && $model->lgu_id === $user->lgu_id
            && $user->can(Permission::ManageUsers->value);
    }
}

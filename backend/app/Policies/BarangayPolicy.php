<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Barangay;
use App\Models\User;

class BarangayPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ViewBarangays->value);
    }

    public function view(User $user, Barangay $barangay): bool
    {
        return $user->lgu_id === $barangay->lgu_id && $user->can(Permission::ViewBarangays->value);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::ManageBarangays->value);
    }

    public function update(User $user, Barangay $barangay): bool
    {
        return $user->lgu_id === $barangay->lgu_id && $user->can(Permission::ManageBarangays->value);
    }

    public function delete(User $user, Barangay $barangay): bool
    {
        return $this->update($user, $barangay);
    }
}

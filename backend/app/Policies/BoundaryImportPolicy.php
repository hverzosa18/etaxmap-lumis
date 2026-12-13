<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\BoundaryImport;
use App\Models\User;

/** Uploading and saving barangay boundaries needs barangays.manage (System Admin). */
class BoundaryImportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ManageBarangays->value);
    }

    public function view(User $user, BoundaryImport $import): bool
    {
        return $user->lgu_id === $import->lgu_id && $user->can(Permission::ManageBarangays->value);
    }

    public function create(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::ManageBarangays->value);
    }

    public function update(User $user, BoundaryImport $import): bool
    {
        return $this->view($user, $import);
    }
}

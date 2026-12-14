<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ParcelImport;
use App\Models\User;

/** Data imports (plan Week 8): System Admins and Tax Mappers run them, within their LGU. */
class ParcelImportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::RunImports->value);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function view(User $user, ParcelImport $import): bool
    {
        return $user->lgu_id === $import->lgu_id && $user->can(Permission::RunImports->value);
    }

    public function update(User $user, ParcelImport $import): bool
    {
        return $this->view($user, $import);
    }

    public function delete(User $user, ParcelImport $import): bool
    {
        return $this->view($user, $import);
    }
}

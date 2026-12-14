<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\MapScan;
use App\Models\User;

/**
 * Cadastral scans (plan Day 48): everyone who sees the Tax Map sees them; those who import data
 * (System Admins and Tax Mappers) upload, rename and remove them.
 */
class MapScanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::ViewParcels->value);
    }

    public function view(User $user, MapScan $scan): bool
    {
        return $user->lgu_id === $scan->lgu_id && $user->can(Permission::ViewParcels->value);
    }

    public function create(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::RunImports->value);
    }

    public function update(User $user, MapScan $scan): bool
    {
        return $user->lgu_id === $scan->lgu_id && $user->can(Permission::RunImports->value);
    }

    public function delete(User $user, MapScan $scan): bool
    {
        return $this->update($user, $scan);
    }
}

<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ParcelExport;
use App\Models\User;

/**
 * Parcel exports (plan Day 46): anyone who can see the parcel list can export it. Each export
 * belongs to the person who made it, as it may hold tax status others are not shown.
 */
class ParcelExportPolicy
{
    public function create(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::ViewParcels->value);
    }

    public function view(User $user, ParcelExport $export): bool
    {
        return $user->lgu_id === $export->lgu_id && $user->id === $export->user_id;
    }

    public function delete(User $user, ParcelExport $export): bool
    {
        return $this->view($user, $export);
    }
}

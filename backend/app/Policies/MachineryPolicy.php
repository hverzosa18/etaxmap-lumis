<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Machinery;
use App\Models\Parcel;
use App\Models\User;

/** Machinery (plan Day 61): seen by everyone who sees parcels, recorded by Encoders and up. */
class MachineryPolicy
{
    public function view(User $user, Machinery $machinery): bool
    {
        return $user->lgu_id === $machinery->lgu_id && $user->can(Permission::ViewParcels->value);
    }

    /** New machinery goes on active parcels only. */
    public function create(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && ! $parcel->isRetired() && $user->can(Permission::EditMachinery->value);
    }

    /** Importing from a spreadsheet, across the LGU's parcels. */
    public function import(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::EditMachinery->value);
    }

    public function update(User $user, Machinery $machinery): bool
    {
        return $user->lgu_id === $machinery->lgu_id && $user->can(Permission::EditMachinery->value);
    }

    public function delete(User $user, Machinery $machinery): bool
    {
        return $this->update($user, $machinery);
    }
}

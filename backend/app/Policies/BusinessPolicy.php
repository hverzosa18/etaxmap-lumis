<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Business;
use App\Models\User;

/** Businesses (plan Day 66): seen by everyone who sees parcels, recorded by Encoders and up. */
class BusinessPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::ViewParcels->value);
    }

    public function view(User $user, Business $business): bool
    {
        return $user->lgu_id === $business->lgu_id && $user->can(Permission::ViewParcels->value);
    }

    /** Adding by hand, and importing a BPLS file. */
    public function create(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::EditBusinesses->value);
    }

    public function update(User $user, Business $business): bool
    {
        return $user->lgu_id === $business->lgu_id && $user->can(Permission::EditBusinesses->value);
    }

    public function delete(User $user, Business $business): bool
    {
        return $this->update($user, $business);
    }
}

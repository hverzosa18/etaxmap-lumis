<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Owner;
use App\Models\User;

/** Anyone who can see parcels can see owners; those who edit parcel details edit owners. */
class OwnerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ViewParcels->value);
    }

    public function view(User $user, Owner $owner): bool
    {
        return $user->lgu_id === $owner->lgu_id && $user->can(Permission::ViewParcels->value);
    }

    public function create(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::EditParcelDetails->value);
    }

    public function update(User $user, Owner $owner): bool
    {
        return $user->lgu_id === $owner->lgu_id && $user->can(Permission::EditParcelDetails->value);
    }

    public function delete(User $user, Owner $owner): bool
    {
        return $this->update($user, $owner);
    }
}

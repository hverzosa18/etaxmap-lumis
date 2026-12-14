<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Building;
use App\Models\Parcel;
use App\Models\User;

/** Buildings (plan Day 56): seen by everyone who sees parcels, recorded by Encoders and up. */
class BuildingPolicy
{
    public function view(User $user, Building $building): bool
    {
        return $user->lgu_id === $building->lgu_id && $user->can(Permission::ViewParcels->value);
    }

    /** New buildings go on active parcels only. */
    public function create(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && ! $parcel->isRetired() && $user->can(Permission::EditBuildings->value);
    }

    public function update(User $user, Building $building): bool
    {
        return $user->lgu_id === $building->lgu_id && $user->can(Permission::EditBuildings->value);
    }

    public function delete(User $user, Building $building): bool
    {
        return $this->update($user, $building);
    }
}

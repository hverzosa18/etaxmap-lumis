<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Parcel;
use App\Models\User;

/**
 * Parcels (plan Days 17-18). Encoders edit details; tax mappers and assessors also draw and
 * change shapes. Only draft parcels can be deleted; others are retired by splits (Phase 2).
 */
class ParcelPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ViewParcels->value);
    }

    public function view(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && $user->can(Permission::ViewParcels->value);
    }

    public function create(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::EditParcelGeometry->value);
    }

    public function update(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && $user->can(Permission::EditParcelDetails->value);
    }

    public function updateGeometry(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && $user->can(Permission::EditParcelGeometry->value);
    }

    public function delete(User $user, Parcel $parcel): bool
    {
        return $this->updateGeometry($user, $parcel) && $parcel->assessment_status === 'draft';
    }

    /** Giving a parcel a PIN, or changing it, is for those who assign PINs (not encoders). */
    public function assignPin(User $user): bool
    {
        return $user->can(Permission::AssignPins->value);
    }

    public function viewTaxStatus(User $user): bool
    {
        return $user->can(Permission::ViewTaxStatus->value);
    }
}

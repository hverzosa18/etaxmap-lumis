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

    /** Parcels retired by a split or merge are kept as they were: read-only. */
    public function update(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && ! $parcel->isRetired() && $user->can(Permission::EditParcelDetails->value);
    }

    public function updateGeometry(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && ! $parcel->isRetired() && $user->can(Permission::EditParcelGeometry->value);
    }

    /** Split (plan Day 36); merging (Day 37) is checked as create plus updateGeometry on each. */
    public function split(User $user, Parcel $parcel): bool
    {
        return $this->updateGeometry($user, $parcel);
    }

    /** Retiring a parcel on its own, or undoing that, is for Assessors. */
    public function retire(User $user, Parcel $parcel): bool
    {
        return $user->lgu_id === $parcel->lgu_id && $user->can(Permission::RetireParcels->value);
    }

    public function delete(User $user, Parcel $parcel): bool
    {
        return $this->updateGeometry($user, $parcel) && $parcel->assessment_status === 'draft';
    }

    /** Giving a parcel the next PIN, or asking for another one, is for those who assign PINs. */
    public function assignPin(User $user): bool
    {
        return $user->can(Permission::AssignPins->value);
    }

    /**
     * Setting a PIN typed by hand (instead of the suggested one), or changing a PIN, needs an
     * Assessor (plan Day 40). Others send a request for approval.
     */
    public function overridePin(User $user): bool
    {
        return $user->can(Permission::ApprovePinOverrides->value);
    }

    public function viewTaxStatus(User $user): bool
    {
        return $user->can(Permission::ViewTaxStatus->value);
    }
}

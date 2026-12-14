<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Section;
use App\Models\User;

/** Tax map sections (plan Day 39): everyone who sees parcels sees them; mappers draw them. */
class SectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ViewParcels->value);
    }

    public function create(User $user): bool
    {
        return $user->lgu_id !== null && $user->can(Permission::EditParcelGeometry->value);
    }

    public function update(User $user, Section $section): bool
    {
        return $user->lgu_id === $section->lgu_id && $user->can(Permission::EditParcelGeometry->value);
    }

    public function delete(User $user, Section $section): bool
    {
        return $this->update($user, $section);
    }
}

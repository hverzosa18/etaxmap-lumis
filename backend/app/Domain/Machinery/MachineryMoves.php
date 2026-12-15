<?php

namespace App\Domain\Machinery;

use Illuminate\Support\Facades\DB;

/** Machinery follows its parcel through a split or merge (plan Day 61). */
final class MachineryMoves
{
    /**
     * Machinery in a building goes where the building went (BuildingShapes::follow runs first);
     * the rest goes to the first new parcel.
     *
     * @param  list<int>  $parentIds
     * @param  list<int>  $childIds
     */
    public static function follow(array $parentIds, array $childIds): void
    {
        if ($parentIds === [] || $childIds === []) {
            return;
        }
        $parents = implode(',', array_map('intval', $parentIds));
        DB::update("update machinery m set parcel_id = coalesce(
                (select b.parcel_id from buildings b where b.id = m.building_id), ?
            ), updated_at = now(), version = version + 1
            where m.parcel_id in ({$parents})", [(int) $childIds[0]]);
    }
}

<?php

namespace App\Domain\Parcels;

use App\Domain\Buildings\BuildingShapes;
use App\Domain\Businesses\BusinessRecords;
use App\Domain\Machinery\MachineryMoves;
use App\Models\Parcel;
use Illuminate\Support\Facades\DB;

/** Retiring parcels replaced by a split or merge, and recording the lineage (plan Days 36-37, 40). */
final class Retirement
{
    /** Refuses a parcel that is retired or changed since the client loaded it. */
    public static function check(Parcel $parcel, int $version): void
    {
        if ($parcel->isRetired()) {
            abort(422, Retirement::name($parcel).' is retired.');
        }
        if ($parcel->version !== $version) {
            abort(409, 'Someone else changed '.Retirement::name($parcel).' since you opened it. Reload it, then try again.');
        }
        if ($parcel->geom === null) {
            abort(422, Retirement::name($parcel).' has no shape on the map yet.');
        }
    }

    /**
     * @param  list<Parcel>  $parents
     * @param  list<Parcel>  $children
     */
    public static function retire(array $parents, array $children, string $kind, ?int $userId): void
    {
        // Their buildings move to the new parcels (plan Day 56).
        BuildingShapes::follow(array_map(fn (Parcel $p) => $p->id, $parents), array_map(fn (Parcel $c) => $c->id, $children));
        // So does their machinery: with its building, or to the first new parcel (plan Day 61).
        MachineryMoves::follow(array_map(fn (Parcel $p) => $p->id, $parents), array_map(fn (Parcel $c) => $c->id, $children));
        // And businesses: to the new parcel they stand on (plan Day 66).
        BusinessRecords::follow(array_map(fn (Parcel $p) => $p->id, $parents), array_map(fn (Parcel $c) => $c->id, $children));
        foreach ($parents as $parent) {
            $parent->retired_at = now();
            $parent->save();
            foreach ($children as $child) {
                DB::table('parcel_lineage')->insert([
                    'lgu_id' => $parent->lgu_id,
                    'parent_id' => $parent->id,
                    'child_id' => $child->id,
                    'kind' => $kind,
                    'created_by' => $userId,
                    'created_at' => now(),
                ]);
            }
        }
    }

    /** "PIN 116-01-003-02-064", or "draft parcel #12" for one without a PIN. */
    public static function name(Parcel $parcel): string
    {
        return $parcel->pin !== null ? "PIN {$parcel->pin}" : "draft parcel #{$parcel->id}";
    }
}

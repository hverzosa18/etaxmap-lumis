<?php

namespace App\Domain\Parcels;

use App\Models\Parcel;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Consolidation (plan Day 37): adjacent parcels in one barangay combined into one new parcel.
 * Gaps narrower than GAP_M between them (common in digitised maps) are closed. In one
 * transaction the new parcel is created as a draft without a PIN, the old ones are retired
 * with their PINs and shapes, and parcel_lineage records where it came from.
 */
final class ParcelMerger
{
    public const MAX_PARCELS = 20;

    /** Parcels this close count as touching; the gap between them becomes part of the result. */
    public const GAP_M = 0.5;

    /** UTM zone 51N, in metres. */
    private const SRID = 32651;

    /**
     * The merged shape and its area, or why the parcels cannot be merged.
     *
     * @param  list<Parcel>  $parcels
     * @return array{geometry: array<string, mixed>, area_sqm: float, gap_closed: bool}
     */
    public static function preview(array $parcels): array
    {
        self::checkTogether($parcels);
        $ids = array_map(fn (Parcel $p) => $p->id, $parcels);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $half = self::GAP_M / 2;
        $srid = self::SRID;

        $row = DB::selectOne("with u as (select ST_Union(ST_MakeValid(geom)) as g from parcels where id in ({$in})),
            c as (select g, case when ST_NumGeometries(g) > 1
                    then ST_Transform(ST_Buffer(ST_Buffer(ST_Transform(g, {$srid}), ?, 'join=mitre mitre_limit=5'), ?, 'join=mitre mitre_limit=5'), 4326)
                    end as closed from u)
            select ST_NumGeometries(g) as parts, ST_NumGeometries(closed) as closed_parts,
                ST_AsGeoJSON(ST_Multi(coalesce(closed, g)), 9) as geometry, ST_Area(coalesce(closed, g)::geography) as area
            from c", [...$ids, $half, -$half]);

        if ((int) $row->parts > 1 && (int) $row->closed_parts !== 1) {
            throw ValidationException::withMessages(['parcel_ids' => 'These parcels do not touch. Only parcels that share a boundary can be merged.']);
        }

        return [
            'geometry' => json_decode((string) $row->geometry, true),
            'area_sqm' => round((float) $row->area, 2),
            'gap_closed' => (int) $row->parts > 1,
        ];
    }

    /**
     * Merges the parcels; returns the new parcel.
     *
     * @param  array<int, int>  $versions  parcel id => version the client loaded
     */
    public static function merge(array $versions, ?int $userId): Parcel
    {
        return DB::transaction(function () use ($versions, $userId) {
            $ids = array_keys($versions);
            sort($ids);
            /** @var list<Parcel> $parcels */
            $parcels = Parcel::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->all();
            if (count($parcels) !== count($ids)) {
                abort(404, 'One of the parcels was not found.');
            }
            foreach ($parcels as $parcel) {
                Retirement::check($parcel, (int) $versions[$parcel->id]);
            }
            $shape = self::preview($parcels);

            // Largest parcel first: where they differ, the merged parcel takes its details.
            usort($parcels, fn (Parcel $a, Parcel $b) => ($b->area_sqm ?? 0) <=> ($a->area_sqm ?? 0));
            $largest = $parcels[0];
            $same = fn (string $field) => count(array_unique(array_map(fn (Parcel $p) => $p->{$field}, $parcels), SORT_REGULAR)) === 1;

            $child = Parcel::create([
                'lgu_id' => $largest->lgu_id,
                'barangay_id' => $largest->barangay_id,
                'section' => $largest->section,
                'classification' => $largest->classification,
                'owner_id' => $same('owner_id') ? $largest->owner_id : null,
                'block_no' => $same('block_no') ? $largest->block_no : null,
                'assessment_status' => 'draft',
                'geom' => app(GeojsonParser::class)->parse($shape['geometry']),
                'remarks' => 'Merged from '.implode(', ', array_map(fn (Parcel $p) => Retirement::name($p), $parcels)).'.',
            ])->refresh();
            Retirement::retire($parcels, [$child], 'merge', $userId);

            return $child;
        });
    }

    /** @param  list<Parcel>  $parcels */
    private static function checkTogether(array $parcels): void
    {
        if (count($parcels) < 2) {
            throw ValidationException::withMessages(['parcel_ids' => 'Choose at least two parcels to merge.']);
        }
        if (count($parcels) > self::MAX_PARCELS) {
            throw ValidationException::withMessages(['parcel_ids' => 'Merge at most '.self::MAX_PARCELS.' parcels at a time.']);
        }
        foreach ($parcels as $parcel) {
            if ($parcel->isRetired()) {
                throw ValidationException::withMessages(['parcel_ids' => Retirement::name($parcel).' was already replaced by a split or merge.']);
            }
            if ($parcel->geom === null) {
                throw ValidationException::withMessages(['parcel_ids' => Retirement::name($parcel).' has no shape on the map yet.']);
            }
        }
        if (count(array_unique(array_map(fn (Parcel $p) => $p->barangay_id, $parcels))) > 1) {
            throw ValidationException::withMessages(['parcel_ids' => 'These parcels are in different barangays. Only parcels in the same barangay can be merged, as the PIN belongs to one barangay.']);
        }
    }
}

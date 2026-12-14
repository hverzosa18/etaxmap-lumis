<?php

namespace App\Domain\Buildings;

use App\Domain\Imports\ImportReader;
use App\Models\Building;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Building shapes in SQL (plan Days 56 and 58): a footprint (stored as a valid MultiPolygon) or
 * a point, read back as GeoJSON with how much of it lies outside the building's parcel.
 */
final class BuildingShapes
{
    /** Footprints smaller than this (m²) are refused as slips of the mouse. */
    public const MIN_FOOTPRINT_SQM = 1.0;

    /** More of a footprint than this (m²) outside its parcel is worth a warning. */
    public const OUTSIDE_TOLERANCE_SQM = 1.0;

    /**
     * The GeoJSON shape as a WKB hex string ready to store, or a validation error.
     *
     * @param  array<string, mixed>  $geometry  Point, Polygon or MultiPolygon
     */
    public static function prepare(array $geometry): string
    {
        try {
            $row = DB::selectOne(
                "with raw as (select ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) as g),
                      fixed as (select case when GeometryType(g) = 'POINT' then g
                                            else ST_Multi(ST_CollectionExtract(ST_MakeValid(g), 3)) end as g from raw)
                 select encode(ST_AsEWKB(g), 'hex') as wkb, GeometryType(g) as kind, ST_IsEmpty(g) as empty,
                        case when GeometryType(g) = 'POINT' then null else ST_Area(g::geography) end as area,
                        ST_XMin(g) as w, ST_YMin(g) as s, ST_XMax(g) as e, ST_YMax(g) as n
                 from fixed",
                [json_encode($geometry)],
            );
        } catch (QueryException) {
            throw ValidationException::withMessages(['geometry' => 'The shape could not be read.']);
        }
        if (! $row || $row->empty || ($row->kind !== 'POINT' && (float) $row->area < self::MIN_FOOTPRINT_SQM)) {
            throw ValidationException::withMessages(['geometry' => 'The footprint has no area. Draw it around the building.']);
        }
        [$w, $s, $e, $n] = ImportReader::PH;
        if ($row->w < $w || $row->e > $e || $row->s < $s || $row->n > $n) {
            throw ValidationException::withMessages(['geometry' => 'The building is not in the Philippines.']);
        }

        return (string) $row->wkb;
    }

    /** Stores the shape (null removes it) and the footprint area worked out from it. */
    public static function store(Building $building, ?string $wkb): void
    {
        DB::update(
            "update buildings set geom = case when ?::text is null then null else ST_GeomFromEWKB(decode(?, 'hex')) end,
                footprint_area_sqm = case when ?::text is null then null when GeometryType(ST_GeomFromEWKB(decode(?, 'hex'))) = 'POINT' then null
                    else round(ST_Area(ST_GeomFromEWKB(decode(?, 'hex'))::geography)::numeric, 2) end
             where id = ?",
            [$wkb, $wkb, $wkb, $wkb, $wkb, $building->id],
        );
    }

    /**
     * Each building's GeoJSON shape and how much lies outside its parcel: m² for a footprint,
     * 0 or -1 (outside) for a point, null when either has no shape.
     *
     * @param  list<int>  $ids
     * @return array<int, array{geometry: array<string, mixed>|null, outside: float|null}>
     */
    public static function shapes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::select(
            "select b.id, ST_AsGeoJSON(b.geom, 7) as geometry,
                case when b.geom is null or p.geom is null then null
                     when GeometryType(b.geom) = 'POINT' then case when ST_Intersects(p.geom, b.geom) then 0 else -1 end
                     else ST_Area(ST_Difference(b.geom, p.geom)::geography) end as outside
             from buildings b join parcels p on p.id = b.parcel_id
             where b.id in (".implode(',', array_fill(0, count($ids), '?')).')',
            $ids,
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id] = [
                'geometry' => $r->geometry === null ? null : (array) json_decode((string) $r->geometry, true),
                'outside' => $r->outside === null ? null : (float) $r->outside,
            ];
        }

        return $out;
    }

    /** @return list<array{code: string, message: string}> */
    public static function warnings(?float $outside): array
    {
        if ($outside === null) {
            return [];
        }
        if ($outside < 0) {
            return [['code' => 'outside_parcel', 'message' => 'The building is outside its parcel.']];
        }
        if ($outside > self::OUTSIDE_TOLERANCE_SQM) {
            return [['code' => 'outside_parcel', 'message' => sprintf('%s m² of the footprint lies outside its parcel.', number_format($outside, 1))]];
        }

        return [];
    }

    /**
     * After a split or merge, the old parcels' buildings move to the new parcel each one stands
     * on (the nearest, for one on an edge).
     *
     * @param  list<int>  $parentIds
     * @param  list<int>  $childIds
     */
    public static function follow(array $parentIds, array $childIds): void
    {
        if ($parentIds === [] || $childIds === []) {
            return;
        }
        $children = implode(',', array_map('intval', $childIds));
        DB::update("update buildings b set parcel_id = coalesce((
                select c.id from parcels c where c.id in ({$children}) and c.geom is not null and b.geom is not null
                order by ST_Distance(c.geom, ST_PointOnSurface(b.geom)), c.id limit 1
            ), {$childIds[0]}), updated_at = now(), version = version + 1
            where b.parcel_id in (".implode(',', array_map('intval', $parentIds)).')');
    }
}

<?php

namespace App\Domain\Gis;

use Illuminate\Support\Facades\DB;

/**
 * Parcels a shape overlaps by more than a tolerance (plan Day 34): each with its PIN, the
 * overlapping area in square metres and the overlap itself as GeoJSON, largest first.
 */
class OverlapChecker
{
    public const LIMIT = 50;

    /**
     * @param  array<string, mixed>  $geometry  GeoJSON Polygon or MultiPolygon, WGS 84
     * @return list<array{parcel_id: int, pin: string|null, overlap_sqm: float, geometry: array<string, mixed>}>
     */
    public static function find(int $lguId, array $geometry, ?int $ignoreParcelId, float $toleranceSqm): array
    {
        $rows = DB::select(<<<'SQL'
            WITH shape AS (SELECT ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)) AS g),
            hits AS (
                SELECT p.id, p.pin, ST_CollectionExtract(ST_Intersection(ST_MakeValid(p.geom), s.g), 3) AS o
                FROM shape s
                -- The spatial index, despite row-level security (migration 2026_12_29_000100).
                CROSS JOIN LATERAL app_parcel_ids_in_box(?, s.g) AS hit(id)
                JOIN parcels p ON p.id = hit.id
                WHERE p.lgu_id = ? AND p.retired_at IS NULL AND p.id IS DISTINCT FROM ? AND ST_Intersects(p.geom, s.g)
            )
            SELECT id, pin, ST_Area(o::geography) AS overlap_sqm, ST_AsGeoJSON(o, 7) AS geometry
            FROM hits WHERE NOT ST_IsEmpty(o) AND ST_Area(o::geography) > ?
            ORDER BY overlap_sqm DESC LIMIT ?
            SQL, [json_encode($geometry), $lguId, $lguId, $ignoreParcelId, $toleranceSqm, self::LIMIT]);

        return array_map(fn ($r) => [
            'parcel_id' => (int) $r->id,
            'pin' => $r->pin,
            'overlap_sqm' => round((float) $r->overlap_sqm, 2),
            'geometry' => json_decode((string) $r->geometry, true),
        ], $rows);
    }

    /**
     * The overlaps as a GeoJSON FeatureCollection, for the map.
     *
     * @param  list<array{parcel_id: int, pin: string|null, overlap_sqm: float, geometry: array<string, mixed>}>  $overlaps
     * @return array<string, mixed>
     */
    public static function featureCollection(array $overlaps): array
    {
        return ['type' => 'FeatureCollection', 'features' => array_map(fn (array $o) => [
            'type' => 'Feature',
            'geometry' => $o['geometry'],
            'properties' => ['parcel_id' => $o['parcel_id'], 'pin' => $o['pin'], 'overlap_sqm' => $o['overlap_sqm']],
        ], $overlaps)];
    }

    /**
     * The barangay whose outline holds the shape's inside point, if any.
     *
     * @param  array<string, mixed>  $geometry  GeoJSON, WGS 84
     */
    public static function barangayFor(int $lguId, array $geometry): ?int
    {
        $id = DB::scalar(<<<'SQL'
            SELECT b.id FROM barangays b
            WHERE b.lgu_id = ? AND b.boundary IS NOT NULL
              AND ST_Intersects(b.boundary, ST_PointOnSurface(ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))))
            LIMIT 1
            SQL, [$lguId, json_encode($geometry)]);

        return $id === null ? null : (int) $id;
    }

    /**
     * The number of the section (plan Day 39) of the barangay whose outline holds the shape.
     *
     * @param  array<string, mixed>  $geometry  GeoJSON
     */
    public static function sectionFor(int $lguId, int $barangayId, array $geometry): ?int
    {
        $number = DB::scalar(<<<'SQL'
            SELECT s.number FROM sections s
            WHERE s.lgu_id = ? AND s.barangay_id = ? AND s.boundary IS NOT NULL
              AND ST_Intersects(s.boundary, ST_PointOnSurface(ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))))
            LIMIT 1
            SQL, [$lguId, $barangayId, json_encode($geometry)]);

        return $number === null ? null : (int) $number;
    }
}

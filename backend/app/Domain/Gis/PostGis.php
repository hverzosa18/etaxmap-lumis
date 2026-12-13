<?php

namespace App\Domain\Gis;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Thin wrapper around PostGIS. Spatial logic lives in SQL here, in one place,
 * instead of being spread across PHP models and controllers.
 */
class PostGis
{
    /** SRID used to store all geometry (WGS84). */
    public const STORAGE_SRID = 4326;

    /** Projected SRID used to measure in metres (UTM zone 51N, covers Luzon). */
    public const METRIC_SRID = 32651;

    public function version(): string
    {
        return (string) DB::scalar('select postgis_lib_version()');
    }

    /**
     * Area in square metres of a GeoJSON polygon given in WGS84.
     *
     * @param  array<string, mixed>  $geojson
     */
    public function areaSqm(array $geojson): float
    {
        return (float) DB::scalar(
            'select ST_Area(ST_Transform(ST_SetSRID(ST_GeomFromGeoJSON(?), ?::int), ?::int))',
            [json_encode($geojson), self::STORAGE_SRID, self::METRIC_SRID],
        );
    }

    /**
     * Checks a GeoJSON polygon before it is stored: whether PostGIS can read it, whether it
     * is valid (and why not), and its extent. Null when PostGIS cannot read it at all.
     *
     * @param  array<string, mixed>  $geojson
     * @return array{valid: bool, reason: string, min_lng: float, min_lat: float, max_lng: float, max_lat: float, points: int}|null
     */
    public function inspect(array $geojson): ?array
    {
        try {
            $row = DB::transaction(fn () => DB::selectOne(
                'select ST_IsValid(g) as valid, ST_IsValidReason(g) as reason, ST_XMin(g) as min_lng, ST_YMin(g) as min_lat,
                        ST_XMax(g) as max_lng, ST_YMax(g) as max_lat, ST_NPoints(g) as points
                 from (select ST_SetSRID(ST_GeomFromGeoJSON(?), ?::int) as g) s',
                [json_encode($geojson), self::STORAGE_SRID],
            ));
        } catch (QueryException) {
            return null;
        }

        return [
            'valid' => (bool) $row->valid,
            'reason' => (string) $row->reason,
            'min_lng' => (float) $row->min_lng,
            'min_lat' => (float) $row->min_lat,
            'max_lng' => (float) $row->max_lng,
            'max_lat' => (float) $row->max_lat,
            'points' => (int) $row->points,
        ];
    }
}

<?php

namespace App\Domain\Gis;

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
}

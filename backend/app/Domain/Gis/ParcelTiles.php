<?php

namespace App\Domain\Gis;

use App\Models\Parcel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Parcel vector tiles (plan Day 49): ST_AsMVT tiles for the zoomed-out tax map, cached per LGU.
 * Each LGU has a tile version, raised whenever one of its parcels changes, so a change is never
 * hidden behind a cached tile.
 */
class ParcelTiles
{
    /** Tiles are made from this zoom in; further out, the map shows boundaries only. */
    public const MIN_ZOOM = 12;

    /** Cached tiles are dropped after a day even without a change. */
    private const TTL = 86400;

    public static function version(int $lguId): int
    {
        return (int) Cache::get("parcel-tiles:{$lguId}:version", 1);
    }

    /** Call after any change to the LGU's parcels. */
    public static function bump(?int $lguId): void
    {
        if ($lguId === null) {
            return;
        }
        $key = "parcel-tiles:{$lguId}:version";
        Cache::add($key, 1);
        Cache::increment($key);
    }

    /** The cache key of one tile, also its ETag: changes when the parcels change. */
    public static function key(int $lguId, bool $withTax, int $z, int $x, int $y): string
    {
        return 'parcel-tiles:'.$lguId.':v'.self::version($lguId).':'.($withTax ? 'tax' : 'plain').":{$z}/{$x}/{$y}";
    }

    /** One tile as Mapbox Vector Tile bytes (empty when no parcel falls in it). */
    public static function tile(int $lguId, bool $withTax, int $z, int $x, int $y): string
    {
        return Cache::remember(self::key($lguId, $withTax, $z, $x, $y), self::TTL, fn () => self::build($lguId, $withTax, $z, $x, $y));
    }

    private static function build(int $lguId, bool $withTax, int $z, int $x, int $y): string
    {
        $tax = $withTax ? ', p.tax_status' : '';
        // Parcels smaller than about a pixel are left out of zoomed-out tiles.
        $minArea = $z < 16 ? (156543.03 / 2 ** $z) ** 2 : 0;
        $result = DB::selectOne(<<<SQL
            with bounds as (select ST_TileEnvelope(?, ?, ?) as env),
            shapes as (
                select p.id, p.pin is not null as has_pin, p.classification, p.assessment_status {$tax},
                       ST_AsMVTGeom(ST_Transform(p.geom, 3857), bounds.env, 4096, 64, true) as geom
                from bounds
                -- The spatial index, despite row-level security (migration 2026_12_29_000100).
                cross join lateral app_parcel_ids_in_box(?, ST_Transform(bounds.env, 4326)) as hit(id)
                join parcels p on p.id = hit.id
                where p.lgu_id = ? and p.retired_at is null and p.geom is not null
                  and coalesce(p.area_sqm, 0) >= ?
            )
            select ST_AsMVT(shapes, 'parcels', 4096, 'geom', 'id') as tile from shapes where geom is not null
            SQL, [$z, $x, $y, $lguId, $lguId, $minArea]);
        $tile = $result?->tile;

        return is_resource($tile) ? (string) stream_get_contents($tile) : (string) $tile;
    }

    /** Registers the version bump on parcel changes made through the model. */
    public static function watch(): void
    {
        Parcel::saved(fn (Parcel $p) => self::bump($p->lgu_id));
        Parcel::deleted(fn (Parcel $p) => self::bump($p->lgu_id));
    }
}

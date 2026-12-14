<?php

namespace App\Domain\Parcels;

use App\Models\Parcel;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Subdivision (plan Day 36): a parcel cut by one or more lines into two or more new parcels.
 * In one transaction the new parcels are created as drafts without PINs (PIN Assignment gives
 * them PINs), the old parcel is retired with its PIN and shape, and parcel_lineage records
 * which parcels came from it.
 */
final class ParcelSplitter
{
    /** Pieces smaller than this (slivers from a line drawn along an edge) are left out. */
    public const MIN_PIECE_SQM = 1.0;

    /** Each line is lengthened by this much at both ends, so a line snapped to the edge still cuts. */
    private const EXTEND_M = 0.5;

    /**
     * The pieces the line(s) would cut the parcel into, largest first.
     *
     * @param  array<string, mixed>  $blade  GeoJSON LineString or MultiLineString
     * @return list<array{geometry: array<string, mixed>, area_sqm: float}>
     */
    public static function pieces(Parcel $parcel, array $blade): array
    {
        $rows = DB::select('with b as (select ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) as l)
            select ST_AsGeoJSON(d.geom, 9) as geometry, ST_Area(d.geom::geography) as area
            from parcels p, b, ST_Dump(ST_CollectionExtract(ST_Split(ST_MakeValid(p.geom), b.l), 3)) d
            where p.id = ?
            order by 2 desc', [json_encode(self::extend($blade)), $parcel->id]);

        $pieces = [];
        foreach ($rows as $row) {
            if ((float) $row->area >= self::MIN_PIECE_SQM) {
                $pieces[] = ['geometry' => json_decode((string) $row->geometry, true), 'area_sqm' => round((float) $row->area, 2)];
            }
        }

        return $pieces;
    }

    /**
     * Splits the parcel; returns the new parcels.
     *
     * @param  array<string, mixed>  $blade
     * @return list<Parcel>
     */
    public static function split(Parcel $parcel, array $blade, int $version, ?int $userId): array
    {
        return DB::transaction(function () use ($parcel, $blade, $version, $userId) {
            $locked = Parcel::whereKey($parcel->id)->lockForUpdate()->firstOrFail();
            Retirement::check($locked, $version);
            $pieces = self::pieces($locked, $blade);
            if (count($pieces) < 2) {
                throw ValidationException::withMessages(['line' => 'Draw a line that crosses the parcel from one edge to another. It did not cut the parcel into two or more parts.']);
            }

            $children = [];
            foreach ($pieces as $piece) {
                $child = Parcel::create([
                    'lgu_id' => $locked->lgu_id,
                    'barangay_id' => $locked->barangay_id,
                    'section' => $locked->section,
                    'classification' => $locked->classification,
                    'owner_id' => $locked->owner_id,
                    'block_no' => $locked->block_no,
                    'assessment_status' => 'draft',
                    'geom' => app(GeojsonParser::class)->parse(['type' => 'MultiPolygon', 'coordinates' => [$piece['geometry']['coordinates']]]),
                    'remarks' => 'Split from '.Retirement::name($locked).'.',
                ]);
                $children[] = $child->refresh();
            }
            Retirement::retire([$locked], $children, 'split', $userId);

            return $children;
        });
    }

    /**
     * Lengthens the first and last segment of each line by EXTEND_M.
     *
     * @param  array<string, mixed>  $blade
     * @return array{type: string, coordinates: list<list<array{0: float, 1: float}>>}
     */
    public static function extend(array $blade): array
    {
        $lines = ($blade['type'] ?? null) === 'LineString' ? [$blade['coordinates']] : (array) ($blade['coordinates'] ?? []);
        $out = [];
        foreach ($lines as $line) {
            $points = array_values(array_map(fn ($p) => [(float) $p[0], (float) $p[1]], (array) $line));
            $n = count($points);
            if ($n >= 2) {
                $points[0] = self::push($points[1], $points[0]);
                $points[$n - 1] = self::push($points[$n - 2], $points[$n - 1]);
            }
            $out[] = $points;
        }

        return ['type' => 'MultiLineString', 'coordinates' => $out];
    }

    /**
     * Moves $to further from $from by EXTEND_M.
     *
     * @param  array{0: float, 1: float}  $from
     * @param  array{0: float, 1: float}  $to
     * @return array{0: float, 1: float}
     */
    private static function push(array $from, array $to): array
    {
        $k = cos(deg2rad($to[1]));
        $dx = ($to[0] - $from[0]) * $k * 111320;
        $dy = ($to[1] - $from[1]) * 111320;
        $length = sqrt($dx * $dx + $dy * $dy);
        if ($length < 1e-6) {
            return $to;
        }
        $scale = self::EXTEND_M / $length;

        return [$to[0] + ($to[0] - $from[0]) * $scale, $to[1] + ($to[1] - $from[1]) * $scale];
    }
}

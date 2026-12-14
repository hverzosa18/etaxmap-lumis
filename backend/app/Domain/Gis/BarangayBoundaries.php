<?php

namespace App\Domain\Gis;

use App\Domain\Imports\ImportReader;
use App\Models\Barangay;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Models\Audit;

/**
 * Changing a barangay's outline on the map: checks, earlier outlines kept, audit.
 *
 * A barangay boundary is a legal limit, so a change is checked against the neighbouring
 * barangays and the barangay's own parcels, the outline it replaces is kept in
 * barangay_boundary_versions, and the change is written to the audit log with its reason.
 */
class BarangayBoundaries
{
    /** Overlaps with a neighbour smaller than this (m²) are slivers along a shared edge, not warnings. */
    public const OVERLAP_TOLERANCE_M2 = 1.0;

    /** At most this many overlaps or parcels are listed. */
    private const LIST_LIMIT = 20;

    /**
     * The drawn shape as a valid WGS 84 MultiPolygon (WKB hex), or a validation error.
     *
     * @param  array<string, mixed>  $geometry  GeoJSON Polygon or MultiPolygon
     */
    public static function prepare(array $geometry): string
    {
        $row = DB::selectOne(
            'select ST_AsEWKB(g) as wkb, ST_IsEmpty(g) as empty, ST_Area(g::geography) as area,
                    ST_XMin(g) as w, ST_YMin(g) as s, ST_XMax(g) as e, ST_YMax(g) as n
             from (select ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)), 3)) as g) x',
            [json_encode($geometry)],
        );
        if (! $row || $row->empty || (float) $row->area < 100) {
            throw ValidationException::withMessages(['geometry' => 'The outline has no area. Draw it around the barangay.']);
        }
        [$w, $s, $e, $n] = ImportReader::PH;
        if ($row->w < $w || $row->e > $e || $row->s < $s || $row->n > $n) {
            throw ValidationException::withMessages(['geometry' => 'The outline is not in the Philippines.']);
        }

        return bin2hex(is_resource($row->wkb) ? (string) stream_get_contents($row->wkb) : (string) $row->wkb);
    }

    /**
     * What saving this outline would do that the user should confirm: overlaps with other
     * barangays, and the barangay's own parcels it would leave outside.
     *
     * @return array{overlaps: list<array{barangay: string, overlap_sqm: float, geometry: array<string, mixed>}>, parcels_outside: int, sample_pins: list<string>, area_ha: float, change_ha: float}
     */
    public static function check(Barangay $barangay, string $wkb): array
    {
        $overlaps = DB::select(
            "with shape as (select ST_GeomFromEWKB(decode(?, 'hex')) as g)
             select b.name, ST_Area(o::geography) as sqm, ST_AsGeoJSON(o, 7) as geometry
             from shape s
             join barangays b on b.lgu_id = ? and b.id <> ? and b.boundary is not null and b.boundary && s.g
             cross join lateral (select ST_CollectionExtract(ST_Intersection(b.boundary, s.g), 3) as o) i
             where not ST_IsEmpty(o) and ST_Area(o::geography) > ?
             order by sqm desc limit ".self::LIST_LIMIT,
            [$wkb, $barangay->lgu_id, $barangay->id, self::OVERLAP_TOLERANCE_M2],
        );
        $outside = DB::selectOne(
            "with shape as (select ST_GeomFromEWKB(decode(?, 'hex')) as g)
             select count(*) as n, array_to_string((array_agg(p.pin order by p.pin) filter (where p.pin is not null))[1:".self::LIST_LIMIT."], ',') as pins
             from parcels p, shape s
             where p.barangay_id = ? and p.retired_at is null and p.geom is not null
               and not ST_Intersects(s.g, ST_PointOnSurface(p.geom))",
            [$wkb, $barangay->id],
        );
        $areas = DB::selectOne(
            "select ST_Area(ST_GeomFromEWKB(decode(?, 'hex'))::geography) / 10000 as new_ha,
                    coalesce((select ST_Area(boundary::geography) from barangays where id = ?), 0) / 10000 as old_ha",
            [$wkb, $barangay->id],
        );
        $pins = (string) ($outside->pins ?? '');

        return [
            'overlaps' => array_map(fn ($o) => [
                'barangay' => (string) $o->name,
                'overlap_sqm' => round((float) $o->sqm, 1),
                'geometry' => (array) json_decode((string) $o->geometry, true),
            ], $overlaps),
            'parcels_outside' => (int) ($outside->n ?? 0),
            'sample_pins' => $pins === '' ? [] : explode(',', $pins),
            'area_ha' => round((float) $areas->new_ha, 2),
            'change_ha' => round((float) $areas->new_ha - (float) $areas->old_ha, 2),
        ];
    }

    /**
     * Keeps the barangays' current outlines as earlier versions, before they are replaced.
     *
     * @param  list<int>  $barangayIds
     */
    public static function keepVersions(array $barangayIds, ?User $by, string $how, ?string $reason = null): void
    {
        if ($barangayIds === []) {
            return;
        }
        DB::insert(
            'insert into barangay_boundary_versions (lgu_id, barangay_id, boundary, boundary_source, replaced_by, replaced_how, reason, created_at)
             select lgu_id, id, boundary, boundary_source, ?, ?, ?, now() from barangays
             where id in ('.implode(',', array_fill(0, count($barangayIds), '?')).') and boundary is not null',
            [$by?->id, $how, $reason, ...$barangayIds],
        );
    }

    /** Saves the outline as drawn on the map, keeping the one it replaces. */
    public static function save(Barangay $barangay, string $wkb, Request $request, string $how, ?string $reason): void
    {
        /** @var User|null $user */
        $user = $request->user();
        DB::transaction(function () use ($barangay, $wkb, $request, $how, $reason, $user) {
            $before = $barangay->boundary_source;
            self::keepVersions([$barangay->id], $user, $how, $reason);
            DB::update(
                "update barangays set boundary = ST_GeomFromEWKB(decode(?, 'hex')), boundary_source = 'drawn', updated_at = now() where id = ?",
                [$wkb, $barangay->id],
            );
            SectionTracer::followBarangays($barangay->lgu_id, [$barangay->id]);
            // Geometry is not an attribute the auditor sees, so the change is recorded here.
            Audit::create([
                'lgu_id' => $barangay->lgu_id,
                'user_type' => User::class,
                'user_id' => $user?->id,
                'event' => 'boundary_updated',
                'auditable_type' => Barangay::class,
                'auditable_id' => $barangay->id,
                'old_values' => ['boundary' => $before === null ? null : "{$before} outline"],
                'new_values' => ['boundary' => ($how === 'restored' ? 'an earlier outline restored on the map' : 'edited on the map').($reason ? ": {$reason}" : '')],
                'url' => $request->fullUrl(),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1023),
            ]);
        });
    }
}

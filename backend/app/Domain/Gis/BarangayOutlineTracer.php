<?php

namespace App\Domain\Gis;

use App\Models\Barangay;
use App\Models\Lgu;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Models\Audit;

/**
 * Provisional barangay outlines, drawn from the LGU's parcels, for when no official boundary
 * file has been uploaded yet.
 *
 * 1. The city's edge: all parcels merged, with gaps up to CLOSE_M × 2 wide (streets) closed
 *    and holes (parks, plazas, wide roads inside the city) filled.
 * 2. Each spot inside it goes to the barangay of the nearest parcel edge (a Voronoi split of
 *    points every SPACING_M along the parcel edges). Neighbouring barangays therefore share one
 *    line, usually down the middle of the street between them, with no gaps or overlaps.
 * 3. Pieces smaller than MIN_PART_M2 (from a parcel coded to a barangay but lying inside
 *    another) are dropped, unless they are all the barangay has.
 * 4. The Voronoi lines zigzag across streets, so every shared line is smoothed by SMOOTH_M
 *    once, between the points where barangays meet, and the outlines are rebuilt from the
 *    smoothed lines. Neighbours therefore keep exactly the same edge.
 *
 * Work is done in UTM zone 51N (metres), which covers Luzon; outlines are stored in WGS 84.
 * By default only barangays without a boundary get one; replacing never touches uploaded ones.
 */
class BarangayOutlineTracer
{
    public const CLOSE_M = 25;

    public const SPACING_M = 4;

    /** Shared lines are smoothed by up to this much, junction to junction. */
    public const SMOOTH_M = 10;

    /** Holes smaller than this inside an outline (rounding slivers) are filled. */
    public const MIN_HOLE_M2 = 100;

    public const MIN_PART_M2 = 1000;

    private const SRID = 32651;

    /**
     * @return array{traced: list<array{id: int, name: string, hectares: float, parts: int}>, skipped: list<string>, city_hectares: float}
     */
    public static function run(Lgu $lgu, bool $replace = false, bool $dryRun = false): array
    {
        return DB::transaction(function () use ($lgu, $replace, $dryRun) {
            $srid = self::SRID;
            DB::statement('drop table if exists tmp_outline_pts, tmp_outline_city, tmp_outline_cells, tmp_outline_raw, tmp_outline_faces, tmp_outline');

            DB::statement("create temp table tmp_outline_pts on commit drop as
                select distinct on (ST_SnapToGrid(d.geom, 0.5)) p.barangay_id, d.geom as g
                from parcels p, lateral ST_DumpPoints(ST_Segmentize(ST_Boundary(ST_Transform(p.geom, {$srid})), ?)) d
                where p.lgu_id = ? and p.geom is not null", [self::SPACING_M, $lgu->id]);
            DB::statement('create index on tmp_outline_pts using gist (g)');

            if ((int) DB::scalar('select count(*) from tmp_outline_pts') === 0) {
                return ['traced' => [], 'skipped' => ['No mapped parcels to trace from.'], 'city_hectares' => 0.0];
            }

            // The city: parcels merged, streets closed, holes filled, specks dropped.
            DB::statement("create temp table tmp_outline_city on commit drop as
                select ST_Union(ST_MakePolygon(ST_ExteriorRing(part.geom))) as g
                from (select (ST_Dump(ST_Buffer(ST_Buffer(ST_Union(ST_Transform(geom, {$srid})), ?, 'quad_segs=4'), ?, 'quad_segs=4'))).geom
                      from parcels where lgu_id = ? and geom is not null) part
                where ST_Area(part.geom) >= ?", [self::CLOSE_M, -self::CLOSE_M, $lgu->id, self::MIN_PART_M2]);

            DB::statement('create temp table tmp_outline_cells on commit drop as
                select (ST_Dump(ST_VoronoiPolygons(ST_Collect(g), 0,
                    ST_Expand((select ST_Envelope(g) from tmp_outline_city), 200)))).geom as c
                from tmp_outline_pts');
            DB::statement('create index on tmp_outline_cells using gist (c)');

            // Cells merged per barangay and cut to the city (on a 5 cm grid, which GEOS 3.9 needs
            // to merge tens of thousands of cells reliably).
            DB::statement('create temp table tmp_outline_raw on commit drop as
                select p.barangay_id, ST_CollectionExtract(ST_Intersection(ST_Union(c.c, 0.05), (select g from tmp_outline_city), 0.05), 3) as g
                from tmp_outline_cells c join tmp_outline_pts p on ST_Intersects(c.c, p.g)
                group by p.barangay_id');
            DB::statement('create index on tmp_outline_raw using gist (g)');

            // Smooth each shared line once (junctions stay put) and rebuild the faces between them.
            DB::statement('create temp table tmp_outline_faces on commit drop as
                with edges as (
                    select (ST_Dump(ST_LineMerge(ST_Union(ST_Boundary(g), 0.05)))).geom as e from tmp_outline_raw
                ), faces as (
                    select (ST_Dump(ST_CollectionExtract(ST_MakeValid(f.g), 3))).geom as g
                    -- Smoothed lines may cross each other: join them again (ST_Union) before rebuilding faces.
                    from (select (ST_Dump(ST_Polygonize(n.g))).geom as g
                          from (select (ST_Dump(ST_Union(ST_SimplifyPreserveTopology(e, ?), 0.05))).geom as g from edges) n) f
                )
                select f.g, (select r.barangay_id from tmp_outline_raw r where ST_Intersects(r.g, ST_PointOnSurface(f.g)) limit 1) as barangay_id
                from faces f where ST_Area(f.g) > 0.5', [self::SMOOTH_M]);
            DB::statement('create index on tmp_outline_faces using gist (g)');

            // A face no barangay claims, or a stray piece under MIN_PART_M2 that is not its
            // barangay's largest, goes to the neighbour it shares the longest border with.
            DB::statement('create temp table tmp_outline on commit drop as
                with parts as (
                    select barangay_id, (ST_Dump(ST_Union(g, 0.05))).geom as g from tmp_outline_faces
                    where barangay_id is not null group by barangay_id
                    union all
                    select null, g from tmp_outline_faces where barangay_id is null
                ), ranked as (
                    select barangay_id, g, ST_Area(g) as area,
                        rank() over (partition by barangay_id order by ST_Area(g) desc) as r from parts
                ), settled as (
                    select coalesce(case when barangay_id is not null and (r = 1 or area >= ?) then barangay_id end,
                        (select n.barangay_id from tmp_outline_faces n
                         where n.barangay_id is not null and n.barangay_id is distinct from ranked.barangay_id and ST_Intersects(n.g, ranked.g)
                         order by ST_Length(ST_Intersection(n.g, ST_Boundary(ranked.g))) desc limit 1),
                        barangay_id) as barangay_id, g
                    from ranked
                )
                select barangay_id, ST_Multi(ST_Union(g, 0.05)) as g, 0 as parts
                from settled where barangay_id is not null group by barangay_id', [self::MIN_PART_M2]);
            DB::statement('update tmp_outline set g = (
                    select ST_Multi(ST_Collect(ST_MakePolygon(ST_ExteriorRing(d.geom), array(
                        select ST_InteriorRingN(d.geom, n) from generate_series(1, ST_NumInteriorRings(d.geom)) n
                        where ST_Area(ST_MakePolygon(ST_InteriorRingN(d.geom, n))) >= ?))))
                    from ST_Dump(g) d)', [self::MIN_HOLE_M2]);
            DB::statement('update tmp_outline set parts = ST_NumGeometries(g)');

            $rows = DB::select('select t.barangay_id as id, b.name, b.boundary is not null as had, b.boundary_source as source,
                    ST_Area(t.g) / 10000 as hectares, t.parts
                from tmp_outline t join barangays b on b.id = t.barangay_id and b.lgu_id = ?
                order by b.name', [$lgu->id]);

            $traced = [];
            $skipped = [];
            foreach ($rows as $row) {
                if ($row->had && ($row->source !== 'traced' || ! $replace)) {
                    $skipped[] = $row->name.($row->source === 'traced'
                        ? ' already has a traced outline (use --replace to trace it again)'
                        : ' has an official or edited boundary, which is kept');

                    continue;
                }
                $traced[] = ['id' => (int) $row->id, 'name' => (string) $row->name, 'hectares' => round((float) $row->hectares, 1), 'parts' => (int) $row->parts];
            }

            if (! $dryRun && $traced !== []) {
                $ids = array_column($traced, 'id');
                DB::update("update barangays b set boundary = ST_Multi(ST_Transform(t.g, 4326)), boundary_source = 'traced', updated_at = now()
                    from tmp_outline t where t.barangay_id = b.id and b.id in (".implode(',', array_fill(0, count($ids), '?')).')', $ids);
                SectionTracer::followBarangays($lgu->id, $ids);
                foreach ($traced as $t) {
                    Audit::create([
                        'lgu_id' => $lgu->id,
                        'event' => 'boundary_updated',
                        'auditable_type' => Barangay::class,
                        'auditable_id' => $t['id'],
                        'old_values' => ['boundary' => null],
                        'new_values' => ['boundary' => 'traced from parcels (provisional)'],
                    ]);
                }
            }

            $city = (float) DB::scalar('select ST_Area(g) / 10000 from tmp_outline_city');
            DB::statement('drop table if exists tmp_outline_pts, tmp_outline_city, tmp_outline_cells, tmp_outline_raw, tmp_outline_faces, tmp_outline');

            return ['traced' => $traced, 'skipped' => $skipped, 'city_hectares' => round($city, 1)];
        });
    }
}

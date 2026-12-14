<?php

namespace App\Domain\Gis;

use App\Models\Lgu;
use Illuminate\Support\Facades\DB;

/**
 * Tax map sections (plan Day 39) from the section numbers parcels already carry, e.g. from an
 * imported PIN: a section row for every barangay and section number in use, and a provisional
 * outline for each. Inside each barangay outline, every spot goes to the section of the
 * nearest parcel edge (a Voronoi split of points every SPACING_M along the edges), so the
 * sections of a barangay fill it with no gaps or overlaps. Outlines drawn by hand are kept.
 *
 * Work is done in UTM zone 51N (metres); outlines are stored in WGS 84.
 */
final class SectionTracer
{
    public const SPACING_M = 4;

    /** Outlines are simplified by this much, to drop the Voronoi zigzag. */
    public const SMOOTH_M = 2;

    private const SRID = 32651;

    /**
     * @param  list<int>|null  $barangayIds  only these barangays (all of the LGU's when null)
     * @return array{created: int, traced: int, kept: int, without_outline: list<string>}
     */
    public static function run(Lgu $lgu, bool $replace = false, bool $dryRun = false, ?array $barangayIds = null): array
    {
        return DB::transaction(function () use ($lgu, $replace, $dryRun, $barangayIds) {
            $srid = self::SRID;
            $only = $barangayIds === null ? '' : ' and p.barangay_id in ('.($barangayIds === [] ? 'null' : implode(',', array_map('intval', $barangayIds))).')';
            $created = (int) DB::scalar("select count(*) from (select distinct barangay_id, section from parcels p
                where lgu_id = ? and section is not null and retired_at is null{$only}
                and not exists (select 1 from sections s where s.barangay_id = p.barangay_id and s.number = p.section)) n", [$lgu->id]);
            if (! $dryRun) {
                DB::insert("insert into sections (lgu_id, barangay_id, number, created_at, updated_at)
                    select distinct lgu_id, barangay_id, section, now(), now() from parcels p
                    where lgu_id = ? and section is not null and retired_at is null{$only}
                    on conflict (barangay_id, number) do nothing", [$lgu->id]);
            }

            DB::statement('drop table if exists tmp_section_pts, tmp_section');
            DB::statement("create temp table tmp_section_pts on commit drop as
                select distinct on (p.barangay_id, ST_SnapToGrid(d.geom, 0.5)) p.barangay_id, p.section, d.geom as g
                from parcels p, lateral ST_DumpPoints(ST_Segmentize(ST_Boundary(ST_Transform(p.geom, {$srid})), ?)) d
                where p.lgu_id = ? and p.geom is not null and p.section is not null and p.retired_at is null{$only}", [self::SPACING_M, $lgu->id]);
            DB::statement('create index on tmp_section_pts using gist (g)');

            DB::statement("create temp table tmp_section on commit drop as
                with cells as (
                    select barangay_id, (ST_Dump(ST_VoronoiPolygons(ST_Collect(g), 0, ST_Expand(ST_Envelope(ST_Collect(g)), 500)))).geom as c
                    from tmp_section_pts group by barangay_id
                ), owned as (
                    select c.barangay_id, c.c,
                        (select p.section from tmp_section_pts p where p.barangay_id = c.barangay_id and ST_Intersects(c.c, p.g) limit 1) as section
                    from cells c
                )
                select o.barangay_id, o.section,
                    ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_SimplifyPreserveTopology(
                        ST_Intersection(ST_Union(o.c, 0.05), ST_Transform(b.boundary, {$srid}), 0.05), ?)), 3)) as g
                from owned o join barangays b on b.id = o.barangay_id and b.boundary is not null
                where o.section is not null
                group by o.barangay_id, o.section, b.boundary", [self::SMOOTH_M]);

            $kept = (int) DB::scalar("select count(*) from sections s join tmp_section t on t.barangay_id = s.barangay_id and t.section = s.number
                where s.boundary is not null and (s.boundary_source = 'drawn' or not ?)", [$replace]);
            $traceable = "from tmp_section t where t.barangay_id = s.barangay_id and t.section = s.number and not ST_IsEmpty(t.g)
                and (s.boundary is null or (s.boundary_source = 'traced' and ?))";
            $traced = (int) DB::scalar("select count(*) from sections s where s.lgu_id = ? and exists (select 1 {$traceable})", [$lgu->id, $replace]);
            if (! $dryRun) {
                DB::update("update sections s set boundary = ST_Transform(t.g, 4326), boundary_source = 'traced', updated_at = now()
                    {$traceable} and s.lgu_id = ?", [$replace, $lgu->id]);
            }

            $without = array_map(fn ($r) => (string) $r->name, DB::select('select b.name from barangays b
                where b.lgu_id = ? and b.boundary is null and exists (select 1 from parcels p where p.barangay_id = b.id and p.section is not null)
                order by b.name', [$lgu->id]));
            DB::statement('drop table if exists tmp_section_pts, tmp_section');

            return ['created' => $created, 'traced' => $traced, 'kept' => $kept, 'without_outline' => $without];
        });
    }

    /**
     * After barangay outlines change: their traced sections are traced again inside the new
     * outlines, so no section keeps the old edge. Sections drawn by hand are left as drawn.
     *
     * @param  list<int>  $barangayIds
     */
    public static function followBarangays(int $lguId, array $barangayIds): void
    {
        $lgu = Lgu::find($lguId);
        if ($lgu !== null && $barangayIds !== []) {
            self::run($lgu, replace: true, barangayIds: $barangayIds);
        }
    }
}

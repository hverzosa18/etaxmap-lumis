<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Global search (plan Day 72) and the dashboard's data quality checks (plan Day 73).
 *
 * As for app_parcel_ids_matching: LIKE and the pg_trgm operators are not LEAKPROOF, so under
 * row-level security their indexes cannot be used. These functions run as the table owner, use
 * the indexes, and return only ids and counts of the caller's own LGU.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists businesses_lower_name_trgm on businesses using gin (lower(name) gin_trgm_ops)');
        DB::statement('create index if not exists businesses_owner_trgm on businesses using gin (lower(owner_name) gin_trgm_ops)');
        DB::statement('create index if not exists buildings_label_trgm on buildings using gin (lower(label) gin_trgm_ops)');

        // Owners, buildings and businesses whose name holds the words, or nearly matches them
        // (a typo, a missing letter), best match first; at most 51 of each.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_search_ids(p_lgu bigint, p_like text, p_term text)
            RETURNS TABLE(kind text, id bigint, score real)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = public, pg_temp
            SET pg_trgm.similarity_threshold = 0.45
            AS $$
            BEGIN
                IF p_lgu IS NULL OR NOT (app_rls_bypass() OR app_current_lgu_id() IS NULL OR app_current_lgu_id() = p_lgu) THEN
                    RETURN;
                END IF;
                RETURN QUERY EXECUTE $q$
                    (SELECT 'owner'::text, o.id, similarity(lower(o.name), $3)::real AS s FROM owners o
                     WHERE o.lgu_id = $1 AND (lower(o.name) LIKE $2 OR lower(o.name) % $3 OR ($2 ~ '[0-9]' AND o.tin LIKE regexp_replace($2, '[^0-9%]', '', 'g')))
                     ORDER BY s DESC, o.id LIMIT 51)
                    UNION ALL
                    (SELECT 'building'::text, b.id, similarity(lower(b.label), $3)::real AS s FROM buildings b
                     WHERE b.lgu_id = $1 AND lower(b.label) LIKE $2
                     ORDER BY s DESC, b.id LIMIT 51)
                    UNION ALL
                    (SELECT 'business'::text, z.id, greatest(similarity(lower(z.name), $3), similarity(lower(coalesce(z.owner_name, '')), $3))::real AS s
                     FROM businesses z
                     WHERE z.lgu_id = $1 AND (lower(z.name) LIKE $2 OR lower(z.name) % $3 OR lower(z.owner_name) LIKE $2
                           OR lower(z.bpls_id) LIKE $2 OR z.tin LIKE $2)
                     ORDER BY s DESC, z.id LIMIT 51)
                $q$ USING p_lgu, p_like, p_term;
            END
            $$
            SQL);

        // Counts for the dashboard's data quality checks.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_lgu_quality(p_lgu bigint)
            RETURNS TABLE(overlaps bigint, area_mismatch bigint, duplicate_owners bigint)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = public, pg_temp
            SET pg_trgm.similarity_threshold = 0.8
            AS $$
            BEGIN
                IF p_lgu IS NULL OR NOT (app_rls_bypass() OR app_current_lgu_id() IS NULL OR app_current_lgu_id() = p_lgu) THEN
                    RETURN;
                END IF;
                RETURN QUERY
                SELECT
                    -- Pairs of active parcels whose insides overlap by more than 1 m².
                    (SELECT count(*) FROM parcels a JOIN parcels b
                        ON b.lgu_id = p_lgu AND b.retired_at IS NULL AND b.id > a.id AND b.geom && a.geom
                       AND ST_Relate(a.geom, b.geom, '2********')
                     WHERE a.lgu_id = p_lgu AND a.retired_at IS NULL AND a.geom IS NOT NULL
                       AND ST_Area(ST_Intersection(ST_MakeValid(a.geom), ST_MakeValid(b.geom))::geography) > 1),
                    -- Mapped area more than 10% off the titled area.
                    (SELECT count(*) FROM parcels p
                     WHERE p.lgu_id = p_lgu AND p.retired_at IS NULL AND p.geom IS NOT NULL AND p.titled_area_sqm > 0
                       AND abs(ST_Area(p.geom::geography) - p.titled_area_sqm) > 0.1 * p.titled_area_sqm),
                    -- Owners whose name is nearly the same as another owner's.
                    (SELECT count(*) FROM owners o
                     WHERE o.lgu_id = p_lgu AND EXISTS (
                        SELECT 1 FROM owners o2 WHERE o2.lgu_id = p_lgu AND o2.id <> o.id AND lower(o2.name) % lower(o.name)));
            END
            $$
            SQL);

        foreach (['app_search_ids(bigint, text, text)', 'app_lgu_quality(bigint)'] as $function) {
            DB::statement("REVOKE ALL ON FUNCTION {$function} FROM PUBLIC");
            DB::statement("GRANT EXECUTE ON FUNCTION {$function} TO ".RowLevelSecurity::role());
        }
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS app_search_ids(bigint, text, text)');
        DB::statement('DROP FUNCTION IF EXISTS app_lgu_quality(bigint)');
        DB::statement('DROP INDEX IF EXISTS businesses_lower_name_trgm');
        DB::statement('DROP INDEX IF EXISTS businesses_owner_trgm');
        DB::statement('DROP INDEX IF EXISTS buildings_label_trgm');
    }
};

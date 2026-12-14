<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spatial lookups that row-level security cannot slow down (plan Day 52 load test).
 *
 * Under RLS, PostgreSQL may only use operators marked LEAKPROOF before the policy check, and
 * PostGIS's bounding-box test (&&) is not one. So "parcels in this box" could not use the
 * spatial index for the app role: it read every parcel of the LGU and filtered them (300 ms
 * per map tile at 100,000 parcels, against 70 ms with the index).
 *
 * This function runs as the table owner, uses the spatial index, and returns only parcel ids,
 * only of the LGU asked for, and only when that is the caller's own LGU (or RLS is bypassed
 * for a super admin, or no LGU is set, as in the console). Callers join the ids back to
 * parcels, whose rows RLS still guards as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_parcel_ids_in_box(p_lgu bigint, p_box geometry)
            RETURNS SETOF bigint
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT id FROM parcels
                WHERE lgu_id = p_lgu AND geom && p_box
                  AND (app_rls_bypass() OR app_current_lgu_id() IS NULL OR app_current_lgu_id() = p_lgu)
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION app_parcel_ids_in_box(bigint, geometry) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION app_parcel_ids_in_box(bigint, geometry) TO '.RowLevelSecurity::role());
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS app_parcel_ids_in_box(bigint, geometry)');
    }
};

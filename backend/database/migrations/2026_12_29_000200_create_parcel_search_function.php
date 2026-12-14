<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Parcel search that row-level security cannot slow down (plan Day 52 load test).
 *
 * LIKE is not LEAKPROOF, so under RLS the PIN, lot, title and owner-name indexes could not be
 * used for the app role: a search for a PIN read all 100,000 parcels of the test LGU (80 ms).
 * As for app_parcel_ids_in_box, this function runs as the table owner, uses the indexes, and
 * returns only parcel ids of the caller's own LGU; parcel rows stay guarded by RLS.
 *
 * Dynamic SQL so each search is planned with its own pattern, which the PIN prefix index needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_parcel_ids_matching(p_lgu bigint, p_prefix text, p_like text)
            RETURNS SETOF bigint
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = public, pg_temp
            ROWS 50
            AS $$
            BEGIN
                IF p_lgu IS NULL OR NOT (app_rls_bypass() OR app_current_lgu_id() IS NULL OR app_current_lgu_id() = p_lgu) THEN
                    RETURN;
                END IF;
                RETURN QUERY EXECUTE $q$
                    SELECT id FROM parcels WHERE lgu_id = $1 AND pin LIKE $2
                    UNION SELECT id FROM parcels WHERE lgu_id = $1 AND lower(lot_no) LIKE $3
                    UNION SELECT id FROM parcels WHERE lgu_id = $1 AND lower(title_no) LIKE $3
                    UNION SELECT p.id FROM owners o JOIN parcels p ON p.owner_id = o.id AND p.lgu_id = $1
                          WHERE o.lgu_id = $1 AND lower(o.name) LIKE $3
                $q$ USING p_lgu, p_prefix, p_like;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION app_parcel_ids_matching(bigint, text, text) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION app_parcel_ids_matching(bigint, text, text) TO '.RowLevelSecurity::role());
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS app_parcel_ids_matching(bigint, text, text)');
    }
};

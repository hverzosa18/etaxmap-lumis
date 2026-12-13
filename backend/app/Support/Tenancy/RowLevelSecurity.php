<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Postgres row-level security for LGU-owned tables (ADR 0001).
 *
 * Web requests run as the non-owner role from config('database.connections.pgsql.app_role')
 * with two session settings: app.lgu_id (the user's LGU) and app.rls_bypass ('on' only for
 * super admins). Migrations, seeders and the console run as the table owner, which RLS does
 * not restrict.
 */
class RowLevelSecurity
{
    /** Enables RLS on a table whose rows belong to the LGU in $column. */
    public static function enable(string $table, string $column = 'lgu_id'): void
    {
        DB::statement("ALTER TABLE \"{$table}\" ENABLE ROW LEVEL SECURITY");
        DB::statement("DROP POLICY IF EXISTS lgu_isolation ON \"{$table}\"");
        DB::statement(<<<SQL
            CREATE POLICY lgu_isolation ON "{$table}"
                USING (app_rls_bypass() OR "{$column}" = app_current_lgu_id())
                WITH CHECK (app_rls_bypass() OR "{$column}" = app_current_lgu_id())
            SQL);
    }

    public static function disable(string $table): void
    {
        DB::statement("DROP POLICY IF EXISTS lgu_isolation ON \"{$table}\"");
        DB::statement("ALTER TABLE \"{$table}\" DISABLE ROW LEVEL SECURITY");
    }

    /** Switches this connection to the app role, scoped to one LGU (or all, for super admins). */
    public static function actAs(?int $lguId, bool $bypass): void
    {
        DB::statement('SET ROLE '.self::role());
        DB::select(
            "select set_config('app.lgu_id', ?, false), set_config('app.rls_bypass', ?, false)",
            [$lguId === null ? '' : (string) $lguId, $bypass ? 'on' : 'off'],
        );
    }

    /** Returns this connection to the owner role with no LGU set. */
    public static function reset(): void
    {
        DB::statement('RESET ROLE');
        DB::select("select set_config('app.lgu_id', '', false), set_config('app.rls_bypass', '', false)");
    }

    public static function role(): string
    {
        $role = config('database.connections.pgsql.app_role');

        return preg_match('/^[a-z_][a-z0-9_]*$/', (string) $role) ? (string) $role : 'etaxmap_app';
    }
}

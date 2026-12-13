<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-level security (ADR 0001): a non-owner role for web requests, helper functions for
 * the policies, and LGU isolation on every LGU-owned table so far. Later migrations that add
 * an LGU-owned table call RowLevelSecurity::enable() for it.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string}> table, LGU column */
    private array $tables = [
        ['lgus', 'id'],
        ['barangays', 'lgu_id'],
        ['users', 'lgu_id'],
    ];

    public function up(): void
    {
        $role = RowLevelSecurity::role();

        // Roles are cluster-wide, so another database (e.g. the test one) may have made it.
        DB::statement(<<<SQL
            DO $$ BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '{$role}') THEN
                    CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
                END IF;
            END $$
            SQL);
        DB::statement("GRANT {$role} TO CURRENT_USER");
        DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role}");
        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$role}");
        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$role}");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_current_lgu_id() RETURNS bigint LANGUAGE sql STABLE AS
            $$ SELECT nullif(current_setting('app.lgu_id', true), '')::bigint $$
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_rls_bypass() RETURNS boolean LANGUAGE sql STABLE AS
            $$ SELECT coalesce(current_setting('app.rls_bypass', true), '') = 'on' $$
            SQL);

        foreach ($this->tables as [$table, $column]) {
            RowLevelSecurity::enable($table, $column);
        }
    }

    public function down(): void
    {
        foreach ($this->tables as [$table]) {
            RowLevelSecurity::disable($table);
        }
        DB::statement('DROP FUNCTION IF EXISTS app_current_lgu_id()');
        DB::statement('DROP FUNCTION IF EXISTS app_rls_bypass()');

        $role = RowLevelSecurity::role();
        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM {$role}");
        DB::statement("ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM {$role}");
        DB::statement("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$role}");
        DB::statement("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$role}");
        DB::statement("REVOKE USAGE ON SCHEMA public FROM {$role}");
        // The role itself is kept: other databases in the cluster may use it.
    }
};

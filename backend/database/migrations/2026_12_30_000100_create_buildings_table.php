<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Buildings on parcels (plan Day 56): a footprint polygon or a point, with type, floors, floor
 * area, year built, structure and condition. Machinery and FAAS link to these later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            // A parcel with buildings cannot be deleted; split and merge move them to the new parcels.
            $table->foreignId('parcel_id')->constrained()->restrictOnDelete();
            $table->string('label', 100)->nullable(); // e.g. "Main house", "Warehouse 2"
            $table->string('kind', 30); // residential, commercial, ...
            $table->unsignedSmallInteger('floors')->nullable();
            $table->decimal('floor_area_sqm', 12, 2)->nullable();
            $table->unsignedSmallInteger('year_built')->nullable();
            $table->string('structure', 30)->nullable(); // concrete, steel, wood, mixed, light
            $table->string('condition', 20)->nullable(); // good, fair, poor, dilapidated
            $table->text('remarks')->nullable();
            $table->geometry('geom', srid: 4326)->nullable(); // MultiPolygon footprint or Point
            $table->decimal('footprint_area_sqm', 12, 2)->nullable(); // computed from a footprint
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['lgu_id', 'parcel_id']);
        });
        DB::statement('create index buildings_geom_idx on buildings using gist (geom)');
        DB::statement("alter table buildings add constraint buildings_geom_type check (geom is null or GeometryType(geom) in ('POINT', 'MULTIPOLYGON'))");
        RowLevelSecurity::enable('buildings');

        // Buildings in a map view by their spatial index, despite row-level security (see
        // 2026_12_29_000100_create_parcel_ids_in_box_function for why).
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_building_ids_in_box(p_lgu bigint, p_box geometry)
            RETURNS SETOF bigint
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT id FROM buildings
                WHERE lgu_id = p_lgu AND geom && p_box
                  AND (app_rls_bypass() OR app_current_lgu_id() IS NULL OR app_current_lgu_id() = p_lgu)
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION app_building_ids_in_box(bigint, geometry) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION app_building_ids_in_box(bigint, geometry) TO '.RowLevelSecurity::role());
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS app_building_ids_in_box(bigint, geometry)');
        Schema::dropIfExists('buildings');
    }
};

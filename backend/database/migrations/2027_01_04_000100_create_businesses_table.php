<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Businesses (plan Day 66): what the business permit office (BPLS) knows about each business,
 * and the parcel and building it operates on. Businesses from the BPLS keep its account number,
 * so later imports and syncs update them instead of adding them again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            // A deleted draft parcel leaves its businesses unlinked, not deleted.
            $table->foreignId('parcel_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('building_id')->nullable()->constrained()->nullOnDelete();
            $table->string('bpls_id', 60)->nullable(); // the BPLS account or business ID number
            $table->string('name', 200);
            $table->string('owner_name', 200)->nullable();
            $table->string('tin', 20)->nullable();
            $table->string('line_of_business', 200)->nullable();
            $table->string('kind', 30);
            $table->string('address', 300)->nullable();
            $table->string('permit_no', 60)->nullable();
            $table->unsignedSmallInteger('permit_year')->nullable();
            $table->string('permit_status', 20)->default('active'); // active, expired, closed
            $table->unsignedInteger('employees')->nullable();
            $table->decimal('capital', 16, 2)->nullable();
            $table->decimal('gross_sales', 16, 2)->nullable();
            $table->date('registered_on')->nullable();
            $table->text('remarks')->nullable();
            $table->geometry('location', subtype: 'point', srid: 4326)->nullable(); // GPS position from the BPLS, if any
            // Where the map shows it: its own position, else its building's or parcel's middle.
            $table->geometry('map_point', subtype: 'point', srid: 4326)->nullable();
            $table->string('parcel_link', 10)->nullable(); // pin, location, manual: how its parcel was found
            $table->string('source', 10)->default('manual'); // manual, file, api
            $table->timestamp('synced_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['lgu_id', 'bpls_id']);
            $table->index(['lgu_id', 'parcel_id']);
            $table->index('building_id');
        });
        DB::statement('create index businesses_map_point_idx on businesses using gist (map_point)');
        DB::statement('create index businesses_name_trgm_idx on businesses using gin (name gin_trgm_ops)');
        RowLevelSecurity::enable('businesses');

        // Businesses in a map view by their spatial index, despite row-level security (see
        // 2026_12_29_000100_create_parcel_ids_in_box_function for why).
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_business_ids_in_box(p_lgu bigint, p_box geometry)
            RETURNS SETOF bigint
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT id FROM businesses
                WHERE lgu_id = p_lgu AND map_point && p_box
                  AND (app_rls_bypass() OR app_current_lgu_id() IS NULL OR app_current_lgu_id() = p_lgu)
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION app_business_ids_in_box(bigint, geometry) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION app_business_ids_in_box(bigint, geometry) TO '.RowLevelSecurity::role());
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS app_business_ids_in_box(bigint, geometry)');
        Schema::dropIfExists('businesses');
    }
};

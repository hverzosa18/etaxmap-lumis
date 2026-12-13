<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Land parcels (plan Days 17 and 19). The database itself repairs invalid shapes and computes
 * the area on every save, so no code path can store a broken polygon or a stale area.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->string('pin', 40)->nullable(); // as formatted by the LGU's PIN format
            $table->unsignedSmallInteger('section')->nullable(); // tax map section
            $table->string('lot_no', 50)->nullable();
            $table->string('block_no', 50)->nullable();
            $table->string('survey_no', 100)->nullable();
            $table->string('title_no', 100)->nullable(); // OCT/TCT number
            $table->foreignId('owner_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('classification', 4);
            $table->geometry('geom', subtype: 'multipolygon', srid: 4326)->nullable();
            $table->double('area_sqm')->nullable(); // set by the database from geom
            $table->decimal('titled_area_sqm', 14, 2)->nullable(); // as stated on the title
            $table->string('assessment_status', 20)->default('draft');
            $table->string('tax_status', 20)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index(['lgu_id', 'barangay_id']);
            $table->index(['lgu_id', 'classification']);
            $table->index(['lgu_id', 'owner_id']);
            $table->index(['lgu_id', 'updated_at', 'id']);
            $table->spatialIndex('geom');
        });

        // One PIN per LGU (plan Day 19); prefix searches on PIN, lot and title numbers.
        DB::statement('create unique index parcels_lgu_pin_unique on parcels (lgu_id, pin) where pin is not null');
        DB::statement('create index parcels_pin_pattern on parcels (lgu_id, pin text_pattern_ops)');
        DB::statement('create index parcels_lot_trgm on parcels using gin (lower(lot_no) gin_trgm_ops)');
        DB::statement('create index parcels_title_trgm on parcels using gin (lower(title_no) gin_trgm_ops)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION parcels_prepare_geometry() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.geom IS NULL THEN
                    NEW.area_sqm := NULL;
                    RETURN NEW;
                END IF;
                -- Repair self-intersections and the like, keep only the polygon parts.
                NEW.geom := ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_SetSRID(NEW.geom, 4326)), 3));
                IF ST_IsEmpty(NEW.geom) THEN
                    RAISE EXCEPTION 'The parcel shape has no area.' USING ERRCODE = '22023';
                END IF;
                -- Area on the ellipsoid, in square metres (ADR 0002).
                NEW.area_sqm := round(ST_Area(NEW.geom::geography)::numeric, 2);
                RETURN NEW;
            END $$;

            CREATE TRIGGER parcels_prepare_geometry
                BEFORE INSERT OR UPDATE OF geom ON parcels
                FOR EACH ROW EXECUTE FUNCTION parcels_prepare_geometry();
            SQL);

        RowLevelSecurity::enable('parcels');
    }

    public function down(): void
    {
        Schema::dropIfExists('parcels');
        DB::unprepared('DROP FUNCTION IF EXISTS parcels_prepare_geometry()');
    }
};

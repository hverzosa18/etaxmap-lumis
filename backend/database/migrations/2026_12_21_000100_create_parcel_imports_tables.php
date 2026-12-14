<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data imports (plan Week 8): an uploaded file is read into a staging table, its columns are
 * mapped to parcel fields, every row is checked, and only then written to the parcels.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcel_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20); // parcels (shapes) or attributes (spreadsheet joined to parcels)
            $table->string('format', 20); // shapefile, geojson, dxf, dwg, kml, gpkg, csv, xlsx, ods
            $table->string('original_name');
            $table->string('path');
            $table->string('source_srs', 20)->nullable(); // chosen when the file has no coordinate system
            $table->string('detected_srs')->nullable(); // what GDAL read from the file
            // uploaded, reading, mapping, validating, validated, committing, committed, failed
            $table->string('status', 20)->default('uploaded');
            $table->text('error')->nullable();
            $table->unsignedInteger('progress')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->jsonb('layers')->default('[]'); // [{name, rows, shapes}]
            $table->jsonb('columns')->default('[]'); // [{name, samples}]
            $table->jsonb('mapping')->default('{}'); // parcel field => source column
            $table->jsonb('options')->default('{}'); // layers chosen, existing PINs, match by
            $table->jsonb('counts')->default('{}');
            $table->unsignedInteger('row_count')->default(0);
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();
            $table->index(['lgu_id', 'created_at']);
        });

        Schema::create('parcel_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parcel_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_no'); // 1-based, in the file's order
            $table->string('layer')->nullable(); // GDAL layer, CAD layer or sheet
            $table->jsonb('attributes')->default('{}');
            $table->geometry('raw', srid: 4326)->nullable(); // as read, in WGS 84
            $table->geometry('geom', subtype: 'multipolygon', srid: 4326)->nullable(); // the parcel shape
            $table->double('area_sqm')->nullable();
            $table->jsonb('values')->default('{}'); // the parcel fields, after mapping
            $table->jsonb('messages')->default('[]'); // [{level, text}]
            $table->string('level', 10)->nullable(); // ok, warning, error, skipped; excluded when its layer is not chosen
            $table->string('action', 10)->nullable(); // create, update, skip
            $table->foreignId('parcel_id')->nullable()->constrained()->nullOnDelete();
            $table->unique(['parcel_import_id', 'row_no']);
            $table->index(['parcel_import_id', 'level']);
            $table->spatialIndex('geom');
        });

        RowLevelSecurity::enable('parcel_imports');
        RowLevelSecurity::enable('parcel_import_rows');
    }

    public function down(): void
    {
        Schema::dropIfExists('parcel_import_rows');
        Schema::dropIfExists('parcel_imports');
    }
};

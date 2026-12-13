<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Barangay boundary uploads (plan Day 14): the upload, and its features in a staging table. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boundary_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_name');
            $table->string('path');
            $table->string('source_srs', 20)->nullable(); // e.g. EPSG:3123 when the file has no .prj
            $table->string('status', 20)->default('uploaded'); // uploaded, processing, ready, failed, saved
            $table->text('error')->nullable();
            $table->unsignedInteger('feature_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->timestamp('saved_at')->nullable();
            $table->timestamps();
            $table->index(['lgu_id', 'created_at']);
        });

        Schema::create('boundary_import_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('boundary_import_id')->constrained()->cascadeOnDelete();
            $table->string('label')->nullable();
            $table->jsonb('properties')->default('{}');
            $table->geometry('geom', subtype: 'multipolygon', srid: 4326);
            $table->double('area_sqm')->default(0);
            $table->foreignId('barangay_id')->nullable()->constrained()->nullOnDelete();
            $table->string('match_method', 10)->nullable(); // code, name, manual
            $table->spatialIndex('geom');
        });

        RowLevelSecurity::enable('boundary_imports');
        RowLevelSecurity::enable('boundary_import_features');
    }

    public function down(): void
    {
        Schema::dropIfExists('boundary_import_features');
        Schema::dropIfExists('boundary_imports');
    }
};

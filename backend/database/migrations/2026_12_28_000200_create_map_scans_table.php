<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Georeferenced cadastral scans (plan Day 48): an uploaded image is cut by GDAL into map tiles
 * kept in object storage, shown on the Tax Map under the parcels.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('map_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('original_name');
            $table->string('path'); // the uploaded file
            $table->string('source_srs', 20)->nullable(); // chosen when the image has no coordinate system
            $table->string('status', 20)->default('uploaded'); // uploaded, processing, ready, failed
            $table->text('error')->nullable();
            $table->jsonb('bounds')->nullable(); // [minLng, minLat, maxLng, maxLat]
            $table->unsignedSmallInteger('min_zoom')->nullable();
            $table->unsignedSmallInteger('max_zoom')->nullable();
            $table->unsignedInteger('tile_count')->default(0);
            $table->timestamps();
            $table->index(['lgu_id', 'created_at']);
        });

        RowLevelSecurity::enable('map_scans');
    }

    public function down(): void
    {
        Schema::dropIfExists('map_scans');
    }
};

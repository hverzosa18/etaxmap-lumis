<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parcel exports (plan Day 46): the filtered parcel list written to a file by a queued job, kept
 * in object storage for a week for its owner to download.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcel_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('format', 20); // geojson, shapefile, kml, csv, xlsx
            $table->jsonb('filters')->default('{}'); // the parcel list's filters
            $table->boolean('with_tax')->default(false); // tax status included (the user may see it)
            $table->string('status', 20)->default('queued'); // queued, running, ready, failed
            $table->text('error')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->string('file_name')->nullable();
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();
            $table->index(['lgu_id', 'user_id', 'created_at']);
        });

        RowLevelSecurity::enable('parcel_exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('parcel_exports');
    }
};

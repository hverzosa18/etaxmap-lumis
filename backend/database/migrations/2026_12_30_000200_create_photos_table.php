<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Photos of anything (plan Day 59): one table for buildings, parcels and, later, machinery and
 * businesses. The file and its thumbnail are in object storage; GPS position and time come from
 * the photo's EXIF data when it has them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->string('photoable_type', 30); // building, parcel (morph map)
            $table->unsignedBigInteger('photoable_id');
            $table->string('path');
            $table->string('thumb_path')->nullable();
            $table->string('original_name');
            $table->string('mime', 50);
            $table->unsignedInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->geometry('location', subtype: 'point', srid: 4326)->nullable();
            $table->string('caption', 200)->nullable();
            $table->string('status', 20)->default('processing'); // processing, ready, failed
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['photoable_type', 'photoable_id']);
            $table->index('lgu_id');
        });
        DB::statement('create index photos_location_idx on photos using gist (location)');
        RowLevelSecurity::enable('photos');
    }

    public function down(): void
    {
        Schema::dropIfExists('photos');
    }
};

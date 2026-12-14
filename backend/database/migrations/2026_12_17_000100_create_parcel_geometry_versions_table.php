<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every earlier shape of a parcel (plan Day 32): before a parcel's shape changes, the old one
 * is copied here with the parcel's version at the time, its area, and who replaced it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcel_geometry_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parcel_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->comment('the parcel version that had this shape');
            $table->geometry('geom', subtype: 'multipolygon', srid: 4326);
            $table->double('area_sqm')->nullable();
            $table->foreignId('replaced_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('replaced_at')->useCurrent();
            $table->index(['parcel_id', 'version']);
        });
        RowLevelSecurity::enable('parcel_geometry_versions');
    }

    public function down(): void
    {
        RowLevelSecurity::disable('parcel_geometry_versions');
        Schema::dropIfExists('parcel_geometry_versions');
    }
};

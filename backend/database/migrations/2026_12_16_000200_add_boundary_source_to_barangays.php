<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a barangay's boundary came from: 'uploaded' (an official file, LGU Settings → Barangays)
 * or 'traced' (drawn from the LGU's parcels by barangays:trace-outlines, provisional).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('barangays', function (Blueprint $table) {
            $table->string('boundary_source', 20)->nullable()->after('boundary');
        });
        DB::table('barangays')->whereNotNull('boundary')->update(['boundary_source' => 'uploaded']);
    }

    public function down(): void
    {
        Schema::table('barangays', function (Blueprint $table) {
            $table->dropColumn('boundary_source');
        });
    }
};

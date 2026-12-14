<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A parcel retired on its own (a duplicate, recorded in error, taken by a road), not by a split
 * or merge: why, and by whom. Split and merge record their reason in parcel_lineage instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcels', function (Blueprint $table) {
            $table->string('retired_reason', 200)->nullable()->after('retired_at');
            $table->foreignId('retired_by')->nullable()->after('retired_reason')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('parcels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retired_by');
            $table->dropColumn('retired_reason');
        });
    }
};

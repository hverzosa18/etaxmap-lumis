<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * For parcels imported from older systems:
 * - classification may be empty ("not classified") when the source had none, rather than a
 *   guessed class that would put a wrong tax rate on a parcel;
 * - source_ref records where a parcel came from (e.g. "gis-app:san_juan_maps_09_27:1234"),
 *   so an import can be traced, checked and re-run without duplicates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcels', function (Blueprint $table) {
            $table->string('classification', 4)->nullable()->change();
            $table->string('source_ref', 120)->nullable()->after('remarks');
        });
        DB::statement('create unique index parcels_lgu_source_ref_unique on parcels (lgu_id, source_ref) where source_ref is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists parcels_lgu_source_ref_unique');
        Schema::table('parcels', function (Blueprint $table) {
            $table->dropColumn('source_ref');
        });
        DB::statement("update parcels set classification = 'R' where classification is null");
        Schema::table('parcels', function (Blueprint $table) {
            $table->string('classification', 4)->nullable(false)->change();
        });
    }
};

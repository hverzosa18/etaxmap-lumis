<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Earlier barangay outlines: kept whenever an outline is edited on the map or replaced by an
 * upload, so a change to a legal boundary can be looked at and undone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('barangay_boundary_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained()->cascadeOnDelete();
            $table->geometry('boundary', subtype: 'multipolygon', srid: 4326);
            $table->string('boundary_source', 20)->nullable(); // uploaded | traced | drawn
            // Who replaced this outline, when and why.
            $table->foreignId('replaced_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('replaced_how', 20); // drawn | uploaded | restored
            $table->string('reason', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['barangay_id', 'id']);
        });

        RowLevelSecurity::enable('barangay_boundary_versions');
    }

    public function down(): void
    {
        Schema::dropIfExists('barangay_boundary_versions');
    }
};

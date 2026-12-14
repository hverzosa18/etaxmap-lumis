<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan Week 7: split and merge (Days 36-37), PIN generation (Day 38), tax map sections (Day 39)
 * and PIN assignment with override requests (Day 40).
 *
 * - parcels.retired_at: a parcel replaced by a split or merge stays, with its shape and PIN, so
 *   the PIN is never given out again; it no longer shows on the map or in lists.
 * - parcel_lineage: which parcels came from which (parent -> child), and how.
 * - sections: tax map sections (index map divisions) inside each barangay. parcels.section
 *   holds the section number, as before.
 * - pin_counters: the last parcel number given out per barangay and section, locked while a
 *   PIN is being assigned.
 * - pin_requests: a PIN typed by hand instead of the suggested one, waiting for an Assessor.
 * - barangays.pin_codes / lgus.config pin_format.codes: the fixed PIN segments (e.g. district
 *   and barangay code) for each barangay and for the whole LGU.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcels', function (Blueprint $table) {
            $table->timestamp('retired_at')->nullable()->after('remarks');
        });
        DB::statement('create index parcels_active_idx on parcels (lgu_id, barangay_id, section) where retired_at is null');

        Schema::table('barangays', function (Blueprint $table) {
            $table->jsonb('pin_codes')->default('{}');
        });

        Schema::create('parcel_lineage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->constrained('parcels')->cascadeOnDelete();
            $table->foreignId('child_id')->constrained('parcels')->cascadeOnDelete();
            $table->string('kind', 10); // split | merge
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['parent_id', 'child_id']);
            $table->index('child_id');
        });

        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('name', 100)->nullable();
            $table->geometry('boundary', subtype: 'multipolygon', srid: 4326)->nullable();
            $table->string('boundary_source', 20)->nullable(); // drawn | traced
            $table->timestamps();

            $table->unique(['barangay_id', 'number']);
            $table->index('lgu_id');
            $table->spatialIndex('boundary');
        });

        Schema::create('pin_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('section');
            $table->unsignedInteger('last_number');
            $table->timestamps();

            $table->unique(['barangay_id', 'section']);
        });

        Schema::create('pin_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parcel_id')->constrained()->cascadeOnDelete();
            $table->string('pin', 40);
            $table->string('suggested_pin', 40)->nullable();
            $table->string('reason', 500);
            $table->string('status', 10)->default('pending'); // pending | approved | rejected
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['lgu_id', 'status']);
        });
        // One open request per parcel at a time.
        DB::statement("create unique index pin_requests_one_pending on pin_requests (parcel_id) where status = 'pending'");

        foreach (['parcel_lineage', 'sections', 'pin_counters', 'pin_requests'] as $table) {
            RowLevelSecurity::enable($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pin_requests');
        Schema::dropIfExists('pin_counters');
        Schema::dropIfExists('sections');
        Schema::dropIfExists('parcel_lineage');
        Schema::table('barangays', fn (Blueprint $table) => $table->dropColumn('pin_codes'));
        DB::statement('drop index if exists parcels_active_idx');
        Schema::table('parcels', fn (Blueprint $table) => $table->dropColumn('retired_at'));
    }
};

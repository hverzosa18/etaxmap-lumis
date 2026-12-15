<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Machinery on parcels (plan Day 61): what it is, what it cost, and since when it is used, from
 * which its depreciated value is worked out (Day 62). It may stand in one of the parcel's buildings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machinery', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parcel_id')->constrained()->restrictOnDelete();
            $table->foreignId('building_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 150);
            $table->string('kind', 30);
            $table->string('brand', 100)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('serial_no', 100)->nullable();
            $table->string('capacity', 100)->nullable(); // e.g. "500 kVA", "20 t/day"
            $table->date('date_acquired')->nullable();
            $table->date('date_operated')->nullable(); // first used: depreciation counts from here
            $table->decimal('acquisition_cost', 14, 2);
            $table->decimal('freight_cost', 14, 2)->default(0);
            $table->decimal('installation_cost', 14, 2)->default(0);
            $table->decimal('other_cost', 14, 2)->default(0); // insurance, duties
            $table->unsignedSmallInteger('useful_life_years')->nullable();
            $table->string('condition', 20)->nullable();
            $table->string('status', 20)->default('in_use'); // in_use, idle, dismantled
            $table->text('remarks')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['lgu_id', 'parcel_id']);
            $table->index('building_id');
        });
        RowLevelSecurity::enable('machinery');
    }

    public function down(): void
    {
        Schema::dropIfExists('machinery');
    }
};

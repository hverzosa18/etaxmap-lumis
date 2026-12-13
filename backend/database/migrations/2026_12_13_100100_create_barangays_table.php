<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('barangays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('psgc_code', 10)->nullable();            // 10-digit PSGC
            $table->string('correspondence_code', 9)->nullable();   // former 9-digit PSGC
            $table->geometry('boundary', subtype: 'multipolygon', srid: 4326)->nullable(); // uploaded on plan Day 14
            $table->timestamps();

            $table->unique(['lgu_id', 'name']);
            $table->unique(['lgu_id', 'correspondence_code']);
            $table->spatialIndex('boundary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barangays');
    }
};

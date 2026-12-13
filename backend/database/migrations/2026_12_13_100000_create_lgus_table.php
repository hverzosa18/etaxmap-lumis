<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lgus', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type');                       // Municipality, Component city, Highly urbanized city, Province
            $table->string('province')->nullable();       // null for Metro Manila cities and provinces themselves
            $table->string('region');
            $table->string('psgc_code', 10)->unique();    // 10-digit PSGC
            $table->string('correspondence_code', 9)->nullable(); // former 9-digit PSGC
            $table->string('income_class')->nullable();
            $table->string('office_name')->nullable();    // e.g. Office of the City Assessor
            $table->string('pin_format')->nullable();     // confirmed against the LGU's own Tax Declarations
            $table->jsonb('config')->default('{}');       // classifications, tax rates, active SMV (plan Day 11)
            $table->string('logo_path')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lgus');
    }
};

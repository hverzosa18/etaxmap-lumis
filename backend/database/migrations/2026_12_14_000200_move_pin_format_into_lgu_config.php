<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The PIN format now lives in lgus.config (schema-validated, plan Day 11). */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('lgus')->whereNotNull('pin_format')->exists()) {
            throw new RuntimeException('lgus.pin_format has values; move them into config.pin_format before dropping the column.');
        }
        Schema::table('lgus', fn (Blueprint $table) => $table->dropColumn('pin_format'));
    }

    public function down(): void
    {
        Schema::table('lgus', fn (Blueprint $table) => $table->string('pin_format')->nullable());
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('barangays', fn (Blueprint $table) => $table->unique(['lgu_id', 'psgc_code']));
    }

    public function down(): void
    {
        Schema::table('barangays', fn (Blueprint $table) => $table->dropUnique(['lgu_id', 'psgc_code']));
    }
};

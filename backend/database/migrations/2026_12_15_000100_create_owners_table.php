<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Property owners (plan Day 16): people, companies or government bodies, per LGU. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create extension if not exists pg_trgm');

        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20)->default('individual'); // individual, company, government, other
            $table->string('name');
            $table->string('tin', 12)->nullable(); // digits only: 9, or 12 with branch code
            $table->string('address', 500)->nullable();
            $table->string('contact_number', 50)->nullable();
            $table->string('email')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index(['lgu_id', 'name']);
        });

        // Fuzzy name search and duplicate checks (pg_trgm), and one owner per TIN in an LGU.
        DB::statement('create index owners_name_trgm on owners using gin (lower(name) gin_trgm_ops)');
        DB::statement('create unique index owners_lgu_tin_unique on owners (lgu_id, tin) where tin is not null');

        RowLevelSecurity::enable('owners');
    }

    public function down(): void
    {
        Schema::dropIfExists('owners');
    }
};

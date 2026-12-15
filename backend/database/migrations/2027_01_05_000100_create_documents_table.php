<?php

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documents about a parcel (plan Day 71): scanned titles, tax declarations, deeds, survey plans
 * and the like. The file is in object storage; the record says what it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lgu_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parcel_id')->constrained()->restrictOnDelete();
            $table->string('kind', 30);
            $table->string('title', 200);
            $table->string('reference_no', 100)->nullable();
            $table->date('issued_on')->nullable();
            $table->string('remarks', 1000)->nullable();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index('parcel_id');
            $table->index('lgu_id');
        });
        RowLevelSecurity::enable('documents');
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};

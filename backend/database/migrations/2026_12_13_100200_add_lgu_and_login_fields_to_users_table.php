<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->unique()->after('name');
            $table->string('email')->nullable()->change();
            // Null only for platform super admins, who are not tied to one LGU.
            $table->foreignId('lgu_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lgu_id');
            $table->dropColumn(['username', 'is_super_admin', 'is_active', 'last_login_at']);
            $table->string('email')->nullable(false)->change();
        });
    }
};

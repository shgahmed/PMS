<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel's default `users` table is kept (auth/spatie/sessions depend on it);
 * CPMS specific columns are added here.  Reference DDL calls this table core_users.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('org_id')->nullable()->after('id')->index();
            $table->string('phone', 30)->nullable()->unique()->after('email');
            // staff | tenant | owner | investor | contractor
            $table->string('user_type', 20)->default('staff')->after('password')->index();
            $table->string('language', 5)->default('bn')->after('user_type');
            $table->boolean('is_active')->default(true)->after('language');
            $table->timestamp('last_login_at')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['last_login_at', 'is_active', 'language', 'user_type']);
            $table->dropUnique(['phone']);
            $table->dropColumn('phone');
            $table->dropIndex(['org_id']);
            $table->dropColumn('org_id');
        });
    }
};

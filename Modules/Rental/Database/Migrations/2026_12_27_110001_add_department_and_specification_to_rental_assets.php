<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_assets', function (Blueprint $table) {
            $table->string('department', 60)->nullable()->after('name');
            $table->string('specification', 500)->nullable()->after('location');
        });
    }

    public function down(): void
    {
        Schema::table('rental_assets', function (Blueprint $table) {
            $table->dropColumn(['department', 'specification']);
        });
    }
};

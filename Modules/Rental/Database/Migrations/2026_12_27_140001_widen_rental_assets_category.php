<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_assets', function (Blueprint $table) {
            $table->string('category', 60)->change();
        });
    }

    public function down(): void
    {
        Schema::table('rental_assets', function (Blueprint $table) {
            $table->string('category', 20)->change();
        });
    }
};

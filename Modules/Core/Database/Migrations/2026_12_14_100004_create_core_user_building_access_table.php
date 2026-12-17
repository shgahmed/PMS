<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which buildings a (non-owner) user may see.  Owner/GM see all.
        Schema::create('core_user_building_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('core_buildings')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'building_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_user_building_access');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->constrained('core_buildings')->cascadeOnDelete();
            $table->string('name', 40);                  // Basement, Ground, 1st ... Rooftop
            $table->smallInteger('level_no');
            $table->timestamps();

            $table->unique(['building_id', 'level_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_floors');
    }
};

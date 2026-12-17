<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_number_series', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30);                       // invoice | receipt | voucher ...
            $table->string('prefix', 20)->default('');
            $table->unsignedBigInteger('last_number')->default(0);
            $table->unsignedTinyInteger('padding')->default(5);
            $table->string('reset_cycle', 10)->default('yearly');   // never | yearly | monthly
            $table->unsignedBigInteger('building_id')->nullable();
            $table->string('current_period', 7)->nullable();
            $table->timestamps();

            $table->unique(['code', 'building_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_number_series');
    }
};

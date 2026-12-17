<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Notice board: building-wise announcements (lift service, water cut, rules ...). building_id null = every building.
        Schema::create('rental_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->cascadeOnDelete();
            $table->string('title', 150);
            $table->text('body');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['building_id', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_notices');
    }
};

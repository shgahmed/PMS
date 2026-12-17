<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->foreignId('floor_id')->constrained('rental_floors');
            $table->string('unit_no', 20);
            $table->string('type', 20)->default('flat');              // flat | shop | office | parking | godown | rooftop
            $table->decimal('size_sqft', 10, 2)->nullable();
            $table->unsignedTinyInteger('bedrooms')->nullable();
            $table->unsignedTinyInteger('bathrooms')->nullable();
            $table->unsignedTinyInteger('balconies')->nullable();
            $table->string('facing', 20)->nullable();
            $table->decimal('base_rent', 12, 2)->default(0);
            $table->decimal('service_charge', 12, 2)->default(0);
            $table->string('furnishing', 20)->default('unfurnished'); // unfurnished | semi | furnished
            $table->json('fittings')->nullable();
            // vacant | occupied | reserved | maintenance | owner_occupied
            $table->string('status', 20)->default('vacant');
            $table->date('vacant_since')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['building_id', 'unit_no']);
            $table->index(['building_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_units');
    }
};

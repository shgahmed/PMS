<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Income that is not rent: parking, billboard, tower, hall hire, vending, interest ...
        Schema::create('rental_income_other', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->string('source', 40);              // parking | billboard | tower | hall | vending | interest | other
            $table->decimal('amount', 14, 2);
            $table->date('date');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['building_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_income_other');
    }
};

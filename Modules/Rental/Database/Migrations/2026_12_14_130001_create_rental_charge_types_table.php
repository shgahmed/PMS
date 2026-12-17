<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_charge_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->string('name_bn', 100)->nullable();
            $table->decimal('default_amount', 12, 2)->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('rental_lease_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained('rental_leases')->cascadeOnDelete();
            $table->foreignId('charge_type_id')->constrained('rental_charge_types');
            $table->decimal('amount', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['lease_id', 'charge_type_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_lease_charges');
        Schema::dropIfExists('rental_charge_types');
    }
};

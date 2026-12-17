<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_deposit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained('rental_leases');
            $table->string('type', 15);                                 // received | adjusted | refunded | forfeited
            $table->decimal('amount', 14, 2);
            $table->date('date');
            $table->string('method', 20)->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('lease_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_deposit_transactions');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Period settle of rented equipment → one construction expense (WIP). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cons_equipment_rent_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->decimal('rent_amount', 14, 2)->default(0);
            $table->decimal('fuel_amount', 14, 2)->default(0);
            $table->decimal('fuel_litre', 12, 2)->default(0);
            $table->decimal('fuel_rate', 12, 4)->nullable();
            $table->decimal('total', 14, 2);
            $table->string('payment_method', 30)->default('cash');
            $table->foreignId('expense_id')->nullable()->constrained('core_expenses')->nullOnDelete();
            $table->foreignId('settled_by')->constrained('users');
            $table->timestamp('settled_at');
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'period_from', 'period_to'], 'cons_eq_rent_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cons_equipment_rent_settlements');
    }
};

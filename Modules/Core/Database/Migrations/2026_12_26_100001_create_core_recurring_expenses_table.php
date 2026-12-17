<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Expenses that come back every month / quarter / year (rent of the head office, internet, guard agency ...). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings');   // null = head office
            $table->foreignId('category_id')->constrained('core_expense_categories');
            $table->foreignId('vendor_id')->nullable()->constrained('core_vendors')->nullOnDelete();
            $table->string('description');
            $table->decimal('amount', 14, 2);
            $table->string('payment_method', 20)->default('cash');
            $table->string('frequency', 10)->default('monthly');         // monthly | quarterly | yearly
            $table->unsignedTinyInteger('day_of_month')->default(1);     // 1-31, a short month uses its last day
            $table->date('start_on');
            $table->date('end_on')->nullable();
            $table->date('next_run_on')->nullable();
            $table->date('last_generated_on')->nullable();
            $table->boolean('auto_approve')->default(false);             // false: the expense waits for an approver
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'next_run_on']);
        });

        Schema::table('core_expenses', function (Blueprint $table) {
            $table->foreignId('recurring_expense_id')->nullable()->after('vendor_id')->constrained('core_recurring_expenses')->nullOnDelete();
            $table->unique(['recurring_expense_id', 'date']);            // one expense per template per due date
        });
    }

    public function down(): void
    {
        Schema::table('core_expenses', function (Blueprint $table) {
            $table->dropUnique(['recurring_expense_id', 'date']);
            $table->dropConstrainedForeignId('recurring_expense_id');
        });
        Schema::dropIfExists('core_recurring_expenses');
    }
};

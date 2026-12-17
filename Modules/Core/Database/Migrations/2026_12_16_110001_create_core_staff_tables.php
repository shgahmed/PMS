<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Caretakers, guards, cleaners, lift operators ... (people we pay a salary to; not necessarily system users)
        Schema::create('core_staff', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 120);
            $table->string('phone', 30)->nullable();
            $table->string('nid', 30)->nullable();
            $table->string('designation', 40)->default('other');
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();   // null = head office
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();                // login, when the person uses the system
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('salary_type', 10)->default('monthly');    // monthly | daily
            $table->decimal('base_salary', 14, 2)->default(0);        // per month, or per day
            $table->string('pay_method', 15)->default('cash');
            $table->string('pay_account', 60)->nullable();            // bKash number / bank account
            $table->string('address')->nullable();
            $table->string('emergency_contact', 150)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['building_id', 'is_active']);
        });

        Schema::create('core_staff_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('core_staff')->cascadeOnDelete();
            $table->date('date');
            $table->string('status', 10);                             // present | late | half_day | absent | leave | holiday
            $table->time('check_in')->nullable();
            $table->time('check_out')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['staff_id', 'date']);
            $table->index('date');
        });

        // Money given to staff before pay day; taken back from the following salaries.
        Schema::create('core_staff_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('core_staff')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('amount', 14, 2);
            $table->decimal('installment', 14, 2)->default(0);        // taken from each salary; 0 = all at once
            $table->string('reason', 255)->nullable();
            $table->foreignId('expense_id')->nullable()->constrained('core_expenses')->nullOnDelete();
            $table->string('status', 10)->default('active');          // active | cancelled
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['staff_id', 'status']);
        });

        // One salary sheet per month and building (scope = building id, or "ho" for head office).
        Schema::create('core_payrolls', function (Blueprint $table) {
            $table->id();
            $table->char('month', 7);
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();
            $table->string('scope', 12);
            $table->string('status', 10)->default('draft');           // draft | final | paid
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['month', 'scope']);
        });

        Schema::create('core_payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained('core_payrolls')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('core_staff');
            $table->string('salary_type', 10);
            $table->decimal('base_salary', 14, 2);
            $table->unsignedTinyInteger('days_in_month');
            $table->decimal('service_days', 5, 1);                    // days of the month the person was employed
            $table->decimal('present_days', 5, 1)->default(0);
            $table->decimal('absent_days', 5, 1)->default(0);
            $table->decimal('leave_days', 5, 1)->default(0);
            $table->decimal('unmarked_days', 5, 1)->default(0);
            $table->decimal('earned', 14, 2)->default(0);             // salary for the days worked
            $table->decimal('bonus', 14, 2)->default(0);
            $table->decimal('advance_deduction', 14, 2)->default(0);
            $table->decimal('other_deduction', 14, 2)->default(0);
            $table->decimal('net', 14, 2)->default(0);
            $table->string('note', 255)->nullable();
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->date('paid_on')->nullable();
            $table->string('paid_method', 15)->nullable();
            $table->foreignId('expense_id')->nullable()->constrained('core_expenses')->nullOnDelete();
            $table->timestamps();

            $table->unique(['payroll_id', 'staff_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_payroll_lines');
        Schema::dropIfExists('core_payrolls');
        Schema::dropIfExists('core_staff_advances');
        Schema::dropIfExists('core_staff_attendance');
        Schema::dropIfExists('core_staff');
    }
};

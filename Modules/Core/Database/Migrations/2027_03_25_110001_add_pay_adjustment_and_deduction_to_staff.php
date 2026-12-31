<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_staff', function (Blueprint $table) {
            $table->decimal('pay_adjustment', 14, 2)->default(0)->after('base_salary');
            $table->decimal('pay_deduction', 14, 2)->default(0)->after('pay_adjustment');
        });

        Schema::table('core_payroll_lines', function (Blueprint $table) {
            $table->decimal('adjustment', 14, 2)->default(0)->after('earned');
            $table->decimal('staff_deduction', 14, 2)->default(0)->after('adjustment');
        });
    }

    public function down(): void
    {
        Schema::table('core_payroll_lines', function (Blueprint $table) {
            $table->dropColumn(['adjustment', 'staff_deduction']);
        });

        Schema::table('core_staff', function (Blueprint $table) {
            $table->dropColumn(['pay_adjustment', 'pay_deduction']);
        });
    }
};

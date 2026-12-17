<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_no', 30)->unique();
            $table->string('module', 20)->default('rental');                  // rental | construction | head_office
            $table->foreignId('building_id')->nullable()->constrained('core_buildings');   // null = head office
            $table->foreignId('category_id')->constrained('core_expense_categories');
            $table->foreignId('vendor_id')->nullable()->constrained('core_vendors')->nullOnDelete();
            $table->date('date');
            $table->string('description')->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('payment_method', 20)->default('cash');            // cash | bkash | nagad | bank | cheque | petty_cash
            $table->foreignId('petty_cash_account_id')->nullable()->constrained('core_petty_cash_accounts');
            $table->string('status', 15)->default('pending');                 // pending | approved | rejected | cancelled
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('status_reason')->nullable();                      // reject / cancel reason
            $table->string('receipt_path')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['building_id', 'date']);
            $table->index(['module', 'date']);
            $table->index('status');
            $table->index(['category_id', 'date']);
        });

        Schema::create('core_petty_cash_txns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('core_petty_cash_accounts');
            $table->string('type', 20);          // float_in | replenish | expense | return | expense_reversal
            $table->decimal('amount', 12, 2);
            $table->date('date');
            $table->foreignId('expense_id')->nullable()->constrained('core_expenses');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['account_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_petty_cash_txns');
        Schema::dropIfExists('core_expenses');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A bank account is a ledger account (asset) plus what the bank calls it.
        Schema::create('core_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained('core_accounts');
            $table->string('bank_name', 100);
            $table->string('branch', 100)->nullable();
            $table->string('account_no', 50)->nullable();
            $table->string('account_title', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One sitting of "tick the lines that the bank statement shows". Only one draft per bank account.
        Schema::create('core_bank_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained('core_bank_accounts')->cascadeOnDelete();
            $table->date('statement_date');
            $table->decimal('statement_balance', 15, 2);
            $table->string('note', 250)->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['bank_account_id', 'finalized_at']);
        });

        // The only thing on a journal line that may change after it is posted: "the bank has shown this".
        Schema::table('core_journal_lines', function (Blueprint $table) {
            $table->foreignId('reconciliation_id')->nullable()->after('memo')->constrained('core_bank_reconciliations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('core_journal_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reconciliation_id');
        });
        Schema::dropIfExists('core_bank_reconciliations');
        Schema::dropIfExists('core_bank_accounts');
    }
};
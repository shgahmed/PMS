<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pending top-ups / returns that wait for Approvals inbox before posting a txn. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_petty_cash_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('core_petty_cash_accounts')->cascadeOnDelete();
            $table->string('type', 20);                 // replenish | return | float_in
            $table->decimal('amount', 14, 2);
            $table->date('date');
            $table->string('note', 255)->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_petty_cash_requests');
    }
};

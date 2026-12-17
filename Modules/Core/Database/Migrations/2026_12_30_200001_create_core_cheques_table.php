<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_cheques', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 10);                          // received | issued
            $table->string('cheque_no', 40)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('party_name', 120);                        // who gave it / who it was written to
            $table->decimal('amount', 14, 2);
            $table->date('cheque_date');                              // the date written on it (a post-dated one is in the future)
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained('core_bank_accounts')->nullOnDelete();   // where it was deposited / drawn from
            $table->string('status', 12)->default('pending');         // pending | deposited | cleared | bounced | cancelled
            $table->date('status_date')->nullable();
            $table->string('note', 250)->nullable();
            $table->string('source_type', 30)->nullable();            // rental_payment ...: what the cheque pays for
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['direction', 'status', 'cheque_date']);
            $table->index(['source_type', 'source_id']);
            $table->index('building_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_cheques');
    }
};
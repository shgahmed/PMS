<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_payments', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_no', 30)->unique();
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->foreignId('tenant_id')->constrained('rental_tenants');
            $table->date('date');
            $table->decimal('amount', 14, 2);
            $table->decimal('allocated_amount', 14, 2)->default(0);
            $table->decimal('advance_credit', 14, 2)->default(0);           // received but not (yet) allocated to a bill
            $table->string('method', 20)->default('cash');                  // cash | bkash | nagad | rocket | bank | cheque | card | online
            $table->string('ref_no', 80)->nullable();                       // TrxID / cheque no
            $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 15)->default('received');              // received | reversed
            $table->string('note')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversed_reason')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'date']);
            $table->index(['building_id', 'date']);
            $table->index(['collected_by', 'status']);
        });

        Schema::create('rental_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('rental_payments');
            $table->foreignId('bill_id')->constrained('rental_bills');
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->index('bill_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_payment_allocations');
        Schema::dropIfExists('rental_payments');
    }
};

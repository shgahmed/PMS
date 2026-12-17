<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_bills', function (Blueprint $table) {
            $table->id();
            $table->string('bill_no', 30)->nullable()->unique();           // assigned when issued
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->foreignId('unit_id')->constrained('rental_units');
            $table->foreignId('lease_id')->constrained('rental_leases');
            $table->foreignId('tenant_id')->constrained('rental_tenants');
            $table->char('billing_month', 7);                              // YYYY-MM
            $table->date('issue_date')->nullable();
            $table->date('due_date');
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('late_fee', 14, 2)->default(0);
            $table->decimal('previous_due', 14, 2)->default(0);            // informational: older unpaid bills
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('advance_adjusted', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('balance', 14, 2)->default(0);
            // draft | issued | partial | paid | cancelled   ("overdue" is derived from due_date)
            $table->string('status', 15)->default('draft');
            $table->boolean('is_locked')->default(false);
            $table->boolean('late_fee_assessed')->default(false);          // late fee for this bill already charged on a later bill
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['lease_id', 'billing_month']);                  // duplicate bill prevention
            $table->index(['building_id', 'billing_month']);
            $table->index(['status', 'due_date']);
            $table->index('tenant_id');
        });

        Schema::create('rental_bill_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained('rental_bills')->cascadeOnDelete();
            $table->foreignId('charge_type_id')->nullable()->constrained('rental_charge_types');
            $table->string('kind', 15)->default('charge');                 // rent | service | charge | late_fee
            $table->unsignedBigInteger('ref_bill_id')->nullable();         // late-fee item: the older bill it penalises
            $table->string('description', 200);
            $table->decimal('qty', 14, 3)->default(1);
            $table->decimal('rate', 14, 2)->default(0);
            $table->decimal('amount', 14, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_bill_items');
        Schema::dropIfExists('rental_bills');
    }
};

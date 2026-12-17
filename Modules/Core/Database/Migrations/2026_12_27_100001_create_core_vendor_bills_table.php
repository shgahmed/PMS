<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What we owe a vendor (goods or work taken on credit). It is not an expense: the cost is booked when we pay,
 * as an ordinary expense that points to the bill (core_expenses.vendor_bill_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_vendor_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('core_vendors');
            $table->foreignId('building_id')->nullable()->constrained('core_buildings');   // null = head office
            $table->string('bill_no', 60)->nullable();                  // the vendor's own invoice number
            $table->date('bill_date');
            $table->date('due_date')->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('description')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 10)->default('open');              // open | cancelled   (paid / partial / overdue are worked out)
            $table->string('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vendor_id', 'status']);
            $table->index(['status', 'due_date']);
            $table->index(['building_id', 'bill_date']);
        });

        Schema::table('core_expenses', function (Blueprint $table) {
            $table->foreignId('vendor_bill_id')->nullable()->after('vendor_id')->constrained('core_vendor_bills')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('core_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendor_bill_id');
        });
        Schema::dropIfExists('core_vendor_bills');
    }
};

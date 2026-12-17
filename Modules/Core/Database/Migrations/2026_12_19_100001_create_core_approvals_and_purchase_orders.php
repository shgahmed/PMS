<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per request that needs somebody's yes / no. Generic: today purchase orders use it.
        Schema::create('core_approvals', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);                          // purchase_order | ...
            $table->string('subject_type', 120);
            $table->unsignedBigInteger('subject_id');
            $table->string('title', 200);
            $table->decimal('amount', 14, 2)->default(0);
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 12)->default('pending');   // pending | approved | rejected | cancelled
            $table->boolean('auto')->default(false);             // approved without a human decision
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'type']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('core_purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('po_no', 30)->unique();
            $table->foreignId('vendor_id')->constrained('core_vendors');
            $table->foreignId('store_id')->constrained('core_stores');   // where the goods will be delivered
            $table->date('order_date');
            $table->date('expected_on')->nullable();
            $table->string('status', 12)->default('draft');   // draft | pending | approved | partial | received | rejected | cancelled | closed
            $table->decimal('total', 14, 2)->default(0);
            $table->string('terms', 500)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('store_id');
        });

        Schema::create('core_purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('core_purchase_orders')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('core_items');
            $table->decimal('qty', 14, 3);
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->decimal('received_qty', 14, 3)->default(0);
        });

        Schema::table('core_stock_docs', function (Blueprint $table) {
            $table->foreignId('purchase_order_id')->nullable()->after('vendor_id')->constrained('core_purchase_orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('core_stock_docs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_order_id');
        });
        Schema::dropIfExists('core_purchase_order_lines');
        Schema::dropIfExists('core_purchase_orders');
        Schema::dropIfExists('core_approvals');
    }
};

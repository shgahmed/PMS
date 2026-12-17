<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The site asks for material (draft -> submitted -> approved | rejected).
        Schema::create('cons_requisitions', function (Blueprint $table) {
            $table->id();
            $table->string('req_no', 30)->unique();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('phase_id')->nullable()->constrained('cons_phases')->nullOnDelete();
            $table->date('needed_by')->nullable();
            $table->string('purpose', 250)->nullable();
            $table->string('status', 12)->default('draft');     // draft | submitted | approved | rejected | cancelled | closed
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_requisition_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requisition_id')->constrained('cons_requisitions')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('core_items');
            $table->foreignId('boq_item_id')->nullable()->constrained('cons_boq_items')->nullOnDelete();
            $table->decimal('qty', 14, 3);
            $table->string('note', 250)->nullable();
            $table->timestamps();

            $table->unique(['requisition_id', 'item_id']);
        });

        // What a supplier would charge for the lines of a requisition (to compare suppliers).
        Schema::create('cons_quotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requisition_id')->constrained('cons_requisitions')->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained('core_vendors');
            $table->date('quoted_on');
            $table->date('valid_until')->nullable();
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->string('terms', 250)->nullable();
            $table->boolean('selected')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('requisition_id');
        });

        Schema::create('cons_quotation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained('cons_quotations')->cascadeOnDelete();
            $table->foreignId('requisition_line_id')->constrained('cons_requisition_lines')->cascadeOnDelete();
            $table->decimal('unit_price', 14, 4);

            $table->unique(['quotation_id', 'requisition_line_id']);
        });

        // The purchase orders (Core) that were made from a requisition.
        Schema::create('cons_requisition_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requisition_id')->constrained('cons_requisitions')->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->unique()->constrained('core_purchase_orders');
            $table->foreignId('quotation_id')->nullable()->constrained('cons_quotations')->nullOnDelete();
            $table->timestamps();
        });

        // The paper side of a delivery (the stock itself is a Core receipt).
        Schema::create('cons_grn', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_doc_id')->unique()->constrained('core_stock_docs');
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained('core_purchase_orders');
            $table->string('challan_no', 60)->nullable();
            $table->string('truck_no', 40)->nullable();
            $table->string('quality', 10)->default('ok');                 // ok | issue (short / damaged - see note)
            $table->string('photo_path')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('vendor_bill_id')->nullable();     // the payable made from this delivery
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('project_id');
        });

        // Material taken from the site store for a phase / floor / BOQ item.
        Schema::create('cons_material_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_doc_id')->unique()->constrained('core_stock_docs');
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('phase_id')->nullable()->constrained('cons_phases')->nullOnDelete();
            $table->string('floor', 40)->nullable();
            $table->string('issued_to', 120)->nullable();                 // contractor / foreman / team
            $table->string('note', 250)->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'phase_id']);
        });

        Schema::create('cons_issue_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained('cons_material_issues')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('core_items');
            $table->foreignId('boq_item_id')->nullable()->constrained('cons_boq_items')->nullOnDelete();
            $table->decimal('qty', 14, 3);
            $table->decimal('unit_cost', 14, 4)->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cons_issue_lines');
        Schema::dropIfExists('cons_material_issues');
        Schema::dropIfExists('cons_grn');
        Schema::dropIfExists('cons_requisition_orders');
        Schema::dropIfExists('cons_quotation_lines');
        Schema::dropIfExists('cons_quotations');
        Schema::dropIfExists('cons_requisition_lines');
        Schema::dropIfExists('cons_requisitions');
    }
};
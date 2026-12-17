<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A contract with a contractor (a Core vendor) for a part of the project.
        Schema::create('cons_work_orders', function (Blueprint $table) {
            $table->id();
            $table->string('wo_no', 30)->unique();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained('core_vendors');
            $table->foreignId('phase_id')->nullable()->constrained('cons_phases')->nullOnDelete();
            $table->string('title', 200);
            $table->string('type', 12)->default('item_rate');          // item_rate | lump_sum | labour_only
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('advance_percent', 5, 2)->default(0);
            $table->decimal('retention_percent', 5, 2)->default(0);
            $table->decimal('tax_percent', 5, 2)->default(0);
            $table->string('status', 12)->default('draft');            // draft | submitted | approved | rejected | completed | cancelled
            $table->text('terms')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
            $table->index('vendor_id');
        });

        Schema::create('cons_wo_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('cons_work_orders')->cascadeOnDelete();
            $table->foreignId('boq_item_id')->nullable()->constrained('cons_boq_items')->nullOnDelete();
            $table->unsignedSmallInteger('seq')->default(0);
            $table->string('description', 250);
            $table->string('unit', 20)->default('LS');
            $table->decimal('qty', 14, 3);
            $table->decimal('rate', 14, 4);
            $table->decimal('amount', 14, 2);
            $table->timestamps();
        });

        // A running-account bill: the certified work to date, less advance, retention, tax and material given.
        Schema::create('cons_ra_bills', function (Blueprint $table) {
            $table->id();
            $table->string('bill_no', 30)->unique();
            $table->foreignId('work_order_id')->constrained('cons_work_orders')->cascadeOnDelete();
            $table->unsignedSmallInteger('seq');                        // RA 1, RA 2 ...
            $table->date('bill_date');
            $table->string('status', 12)->default('draft');            // draft | submitted | approved | rejected | cancelled
            $table->decimal('gross_to_date', 14, 2)->default(0);
            $table->decimal('previous_gross', 14, 2)->default(0);
            $table->decimal('gross_this', 14, 2)->default(0);
            $table->decimal('advance_recovery', 14, 2)->default(0);
            $table->decimal('retention', 14, 2)->default(0);
            $table->decimal('tax', 14, 2)->default(0);
            $table->decimal('material_deduction', 14, 2)->default(0);
            $table->decimal('other_deduction', 14, 2)->default(0);
            $table->string('other_note', 250)->nullable();
            $table->decimal('net', 14, 2)->default(0);
            $table->unsignedBigInteger('vendor_bill_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();

            $table->unique(['work_order_id', 'seq']);
        });

        Schema::create('cons_ra_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ra_bill_id')->constrained('cons_ra_bills')->cascadeOnDelete();
            $table->foreignId('wo_item_id')->constrained('cons_wo_items');
            $table->decimal('cum_qty', 14, 3);
            $table->decimal('prev_qty', 14, 3);
            $table->decimal('this_qty', 14, 3);
            $table->decimal('rate', 14, 4);
            $table->decimal('amount', 14, 2);                           // this_qty x rate
        });

        // The measurement book: how much of an item was done (at a floor), certified by an engineer.
        Schema::create('cons_measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('cons_work_orders')->cascadeOnDelete();
            $table->foreignId('wo_item_id')->constrained('cons_wo_items')->cascadeOnDelete();
            $table->date('date');
            $table->string('floor', 40)->nullable();
            $table->decimal('qty', 14, 3);
            $table->string('note', 250)->nullable();
            $table->string('photo_path')->nullable();
            $table->string('status', 10)->default('recorded');         // recorded | certified | rejected
            $table->foreignId('measured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('certified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('certified_at')->nullable();
            $table->string('certify_note', 250)->nullable();
            $table->foreignId('ra_bill_id')->nullable()->constrained('cons_ra_bills')->nullOnDelete();
            $table->timestamps();

            $table->index(['work_order_id', 'status']);
        });

        // The supplier bills (Core) that belong to a work order: advance, running bills, retention release.
        Schema::create('cons_wo_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('cons_work_orders')->cascadeOnDelete();
            $table->foreignId('vendor_bill_id')->unique()->constrained('core_vendor_bills');
            $table->string('kind', 10);                                 // advance | ra | retention
            $table->foreignId('ra_bill_id')->nullable()->constrained('cons_ra_bills')->nullOnDelete();
            $table->timestamps();
        });

        // Material given to a contractor is taken off his bill.
        Schema::table('cons_material_issues', function (Blueprint $table) {
            $table->foreignId('work_order_id')->nullable()->after('phase_id')->constrained('cons_work_orders')->nullOnDelete();
        });

        // retention released so far (the release itself is a bill in cons_wo_bills)
        Schema::table('cons_work_orders', function (Blueprint $table) {
            $table->decimal('retention_released', 14, 2)->default(0)->after('tax_percent');
        });
    }

    public function down(): void
    {
        Schema::table('cons_work_orders', fn (Blueprint $t) => $t->dropColumn('retention_released'));
        Schema::table('cons_material_issues', function (Blueprint $table) {
            $table->dropConstrainedForeignId('work_order_id');
        });
        Schema::dropIfExists('cons_wo_bills');
        Schema::dropIfExists('cons_measurements');
        Schema::dropIfExists('cons_ra_bill_lines');
        Schema::dropIfExists('cons_ra_bills');
        Schema::dropIfExists('cons_wo_items');
        Schema::dropIfExists('cons_work_orders');
    }
};
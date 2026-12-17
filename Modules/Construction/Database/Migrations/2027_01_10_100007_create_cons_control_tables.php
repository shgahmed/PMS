<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cons_equipment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('type', 30)->nullable();
            $table->string('ownership', 10)->default('owned');             // owned | rented
            $table->decimal('rent_rate', 12, 2)->nullable();
            $table->string('rent_basis', 10)->nullable();                  // day | hour | month
            $table->foreignId('supplier_id')->nullable()->constrained('core_vendors')->nullOnDelete();
            $table->date('in_date')->nullable();
            $table->date('out_date')->nullable();
            $table->string('status', 15)->default('active');
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_equipment_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_id')->constrained('cons_equipment')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('hours', 5, 2)->default(0);
            $table->decimal('fuel_litre', 8, 2)->default(0);
            $table->string('operator', 100)->nullable();
            $table->foreignId('phase_id')->nullable()->constrained('cons_phases')->nullOnDelete();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['equipment_id', 'date']);
        });

        Schema::create('cons_variation_orders', function (Blueprint $table) {
            $table->id();
            $table->string('vo_no', 30)->unique();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained('cons_work_orders')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('core_expense_categories')->nullOnDelete();
            $table->text('description');
            $table->decimal('cost_impact', 16, 2)->default(0);
            $table->smallInteger('time_impact_days')->default(0);
            $table->string('status', 15)->default('pending');              // pending | approved | rejected
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_rfi', function (Blueprint $table) {
            $table->id();
            $table->string('rfi_no', 30)->unique();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('subject', 180);
            $table->foreignId('raised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('to_person', 120)->nullable();
            $table->text('question');
            $table->text('reply')->nullable();
            $table->string('status', 10)->default('open');                 // open | answered | closed
            $table->date('due_date')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->date('date');
            $table->string('title', 150)->nullable();
            $table->json('attendees')->nullable();
            $table->text('minutes')->nullable();
            $table->json('action_items')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'date']);
        });

        Schema::create('cons_risks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('description', 255);
            $table->unsignedTinyInteger('probability')->default(1);
            $table->unsignedTinyInteger('impact')->default(1);
            $table->string('mitigation', 255)->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10)->default('open');                 // open | mitigated | closed | occurred
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_funding_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('source_type', 15);                             // own | loan | partner | customer_advance
            $table->string('name', 150)->nullable();
            $table->decimal('amount', 16, 2)->default(0);
            $table->decimal('received', 16, 2)->default(0);
            $table->decimal('interest_rate', 5, 2)->nullable();
            $table->date('date')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'source_type']);
        });

        Schema::create('cons_cashflow_plan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->char('month', 7);
            $table->decimal('planned_outflow', 16, 2)->default(0);
            $table->decimal('planned_inflow', 16, 2)->default(0);
            $table->decimal('actual_outflow', 16, 2)->default(0);
            $table->decimal('actual_inflow', 16, 2)->default(0);
            $table->timestamps();

            $table->unique(['project_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cons_cashflow_plan');
        Schema::dropIfExists('cons_funding_sources');
        Schema::dropIfExists('cons_risks');
        Schema::dropIfExists('cons_meetings');
        Schema::dropIfExists('cons_rfi');
        Schema::dropIfExists('cons_variation_orders');
        Schema::dropIfExists('cons_equipment_usage');
        Schema::dropIfExists('cons_equipment');
    }
};

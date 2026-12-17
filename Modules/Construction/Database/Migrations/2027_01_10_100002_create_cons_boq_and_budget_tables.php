<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A BOQ (bill of quantities) has versions: Original, Revised-1 ... Only the newest one is edited.
        Schema::create('cons_boq_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->unsignedSmallInteger('version_no');
            $table->string('label', 60);
            $table->string('note', 250)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'version_no']);
        });

        Schema::create('cons_boq_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('cons_boq_versions')->cascadeOnDelete();
            $table->foreignId('phase_id')->nullable()->constrained('cons_phases')->nullOnDelete();
            $table->unsignedInteger('seq')->default(0);
            $table->string('code', 30)->nullable();
            $table->string('description', 250);
            $table->string('trade', 20)->default('civil');            // civil | structural | finishing | electrical | ...
            $table->string('cost_head', 15)->default('material');     // material | labour | contractor | equipment | overhead
            $table->string('floor', 40)->nullable();
            $table->string('unit', 15);
            $table->decimal('qty', 14, 3);
            $table->decimal('rate', 14, 2);
            $table->decimal('amount', 16, 2);                         // qty x rate, kept so that sums are cheap
            $table->string('notes', 250)->nullable();
            $table->timestamps();

            $table->index(['version_id', 'seq']);
            $table->index(['project_id', 'phase_id']);
        });

        Schema::create('cons_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('boq_version_id')->nullable()->constrained('cons_boq_versions')->nullOnDelete();
            $table->decimal('contingency_percent', 5, 2)->default(5);
            $table->string('status', 10)->default('draft');           // draft | approved
            $table->decimal('total', 16, 2)->default(0);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });

        // One line per cost head (an expense category of the construction module).
        Schema::create('cons_budget_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained('cons_budgets')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('core_expense_categories');
            $table->decimal('amount', 16, 2)->default(0);
            $table->string('source', 12)->default('manual');          // boq | manual | contingency
            $table->timestamps();

            $table->unique(['budget_id', 'category_id']);
        });

        // Money moved from one line to another after the budget was approved (with a decision).
        Schema::create('cons_budget_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained('cons_budgets')->cascadeOnDelete();
            $table->foreignId('from_category_id')->constrained('core_expense_categories');
            $table->foreignId('to_category_id')->constrained('core_expense_categories');
            $table->decimal('amount', 16, 2);
            $table->string('reason', 250);
            $table->string('status', 10)->default('pending');         // pending | approved | rejected
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 250)->nullable();
            $table->timestamps();

            $table->index(['budget_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cons_budget_transfers');
        Schema::dropIfExists('cons_budget_lines');
        Schema::dropIfExists('cons_budgets');
        Schema::dropIfExists('cons_boq_items');
        Schema::dropIfExists('cons_boq_versions');
    }
};
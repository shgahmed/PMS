<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A construction project. It owns a building record (lifecycle "under_construction") that Rental takes over at handover.
        Schema::create('cons_projects', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('building_id')->unique()->constrained('core_buildings');
            $table->string('name', 150);
            // planning | approvals | active | on_hold | completed | handed_over | cancelled
            $table->string('status', 20)->default('planning')->index();
            $table->decimal('land_area', 12, 2)->nullable();
            $table->string('land_unit', 10)->default('katha');            // katha | decimal | bigha | sqft
            $table->string('plot_no', 60)->nullable();
            $table->string('dag_no', 60)->nullable();
            $table->string('mouza', 100)->nullable();
            $table->unsignedSmallInteger('floors_planned')->nullable();
            $table->unsignedSmallInteger('basements')->default(0);
            $table->unsignedSmallInteger('units_planned')->nullable();
            $table->decimal('area_sqft_planned', 12, 2)->nullable();
            $table->foreignId('project_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('planned_start')->nullable();
            $table->date('planned_end')->nullable();
            $table->date('actual_start')->nullable();
            $table->date('actual_end')->nullable();
            $table->decimal('budget_total', 16, 2)->default(0);
            $table->decimal('progress', 5, 2)->default(0);                 // kept up to date from the tasks
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('cons_project_stakeholders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('role', 30);                                    // landowner | architect | structural_engineer | consultant | contractor | bank | authority | other
            $table->string('name', 150);
            $table->string('company', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('note', 250)->nullable();
            $table->timestamps();
        });

        Schema::create('cons_phases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->unsignedSmallInteger('seq')->default(0);
            $table->string('name', 150);
            $table->string('name_bn', 150)->nullable();
            $table->decimal('weight', 7, 2)->default(1);                   // share of the project (the standard phases add up to 100)
            $table->date('planned_start')->nullable();
            $table->date('planned_end')->nullable();
            $table->date('actual_start')->nullable();
            $table->date('actual_end')->nullable();
            $table->decimal('progress', 5, 2)->default(0);                 // from its tasks, or typed in when it has none
            $table->timestamps();

            $table->index(['project_id', 'seq']);
        });

        Schema::create('cons_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('phase_id')->constrained('cons_phases')->cascadeOnDelete();
            $table->unsignedSmallInteger('seq')->default(0);
            $table->string('title', 200);
            $table->decimal('weight', 7, 2)->default(1);
            $table->date('planned_start')->nullable();
            $table->date('planned_end')->nullable();
            $table->date('actual_start')->nullable();
            $table->date('actual_end')->nullable();
            $table->decimal('progress', 5, 2)->default(0);
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['phase_id', 'seq']);
        });

        // "this task can start when that one is finished"
        Schema::create('cons_task_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('cons_tasks')->cascadeOnDelete();
            $table->foreignId('depends_on_id')->constrained('cons_tasks')->cascadeOnDelete();

            $table->unique(['task_id', 'depends_on_id']);
        });

        // Permits and clearances (RAJUK / CDA plan, fire service, utilities ...)
        Schema::create('cons_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->unsignedSmallInteger('seq')->default(0);
            $table->string('kind', 30);                                    // template key, or "other"
            $table->string('title', 200);
            $table->string('title_bn', 200)->nullable();
            $table->string('authority', 100)->nullable();
            $table->string('stage', 5)->default('pre');                    // pre = needed before building starts, post = at the end
            $table->boolean('mandatory')->default(false);
            // not_started | applied | in_review | approved | rejected
            $table->string('status', 15)->default('not_started');
            $table->string('reference_no', 80)->nullable();
            $table->date('applied_on')->nullable();
            $table->date('approved_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->decimal('fee', 14, 2)->nullable();
            $table->unsignedBigInteger('vault_document_id')->nullable();   // the paper itself, kept in the document vault
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cons_approvals');
        Schema::dropIfExists('cons_task_links');
        Schema::dropIfExists('cons_tasks');
        Schema::dropIfExists('cons_phases');
        Schema::dropIfExists('cons_project_stakeholders');
        Schema::dropIfExists('cons_projects');
    }
};

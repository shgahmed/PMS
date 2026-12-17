<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cons_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('type', 25);                                    // pre_pour | rebar | shuttering | waterproofing | plaster | mep | other
            $table->string('floor_label', 30)->nullable();
            $table->foreignId('task_id')->nullable()->constrained('cons_tasks')->nullOnDelete();
            $table->json('checklist')->nullable();
            $table->string('result', 10)->default('pending');              // pending | pass | fail | rework
            $table->foreignId('inspector_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('date');
            $table->json('photos')->nullable();
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'type', 'date']);
        });

        Schema::create('cons_ncr', function (Blueprint $table) {
            $table->id();
            $table->string('ncr_no', 30)->unique();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('source_type', 25)->nullable();                 // inspection | material_test | manual
            $table->unsignedBigInteger('source_id')->nullable();
            $table->text('description');
            $table->string('severity', 10)->default('minor');             // minor | major | critical
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_date')->nullable();
            $table->string('status', 12)->default('open');                 // open | in_progress | closed
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_material_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('test_type', 20);                               // cube | rod | soil | brick | slump | other
            $table->string('sample_ref', 60)->nullable();
            $table->string('floor_label', 30)->nullable();
            $table->date('cast_date')->nullable();
            $table->unsignedTinyInteger('age_days')->nullable();           // 7 | 28 for cubes
            $table->date('due_date')->nullable();
            $table->date('test_date')->nullable();
            $table->decimal('result_value', 12, 3)->nullable();
            $table->decimal('standard_value', 12, 3)->nullable();
            $table->boolean('pass_flag')->nullable();
            $table->string('lab_name', 120)->nullable();
            $table->string('report_path')->nullable();                     // lab report file (local disk)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('due_date');
            $table->index(['project_id', 'test_type']);
        });

        Schema::create('cons_safety_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->date('date');
            $table->string('type', 20);                                    // injury | near_miss | property_damage | fire
            $table->string('injured_person', 150)->nullable();
            $table->text('description');
            $table->string('action_taken', 255)->nullable();
            $table->decimal('cost', 14, 2)->default(0);
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'date']);
        });

        Schema::create('cons_snags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('unit_label', 30);
            $table->string('area', 60)->nullable();
            $table->string('description', 255);
            $table->string('photo_before')->nullable();
            $table->string('photo_after')->nullable();
            $table->foreignId('assigned_vendor_id')->nullable()->constrained('core_vendors')->nullOnDelete();
            $table->date('due_date')->nullable();
            $table->string('status', 12)->default('open');                 // open | fixed | verified | closed
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'unit_label', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cons_snags');
        Schema::dropIfExists('cons_safety_incidents');
        Schema::dropIfExists('cons_material_tests');
        Schema::dropIfExists('cons_ncr');
        Schema::dropIfExists('cons_inspections');
    }
};

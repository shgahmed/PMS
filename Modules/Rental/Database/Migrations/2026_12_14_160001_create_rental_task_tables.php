<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What has to be done, how often and by whom (the "master list").
        Schema::create('rental_task_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings');   // null = every building
            $table->string('title', 200);
            $table->string('title_bn', 200)->nullable();
            $table->text('description')->nullable();
            $table->string('frequency', 15)->default('daily');          // daily | weekly | monthly
            $table->json('frequency_meta')->nullable();                 // {weekday: 0-6 (0 = Sunday)} | {day_of_month: 1-31}
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();                       // deadline of the day; after it a pending task is "overdue"
            $table->string('role', 40)->default('caretaker');           // caretaker | cleaner | guard | building_manager | any
            $table->boolean('photo_required')->default(false);
            $table->string('input_type', 15)->default('check');         // check | number | text | pass_fail
            $table->string('input_label', 80)->nullable();
            $table->string('priority', 10)->default('normal');          // low | normal | high | critical
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['building_id', 'is_active']);
        });

        // One row per template x building x day. The settings are copied so that editing a
        // template later never rewrites history.
        Schema::create('rental_task_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->nullable()->constrained('rental_task_templates')->nullOnDelete();
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->date('date');
            $table->string('title', 200);
            $table->string('title_bn', 200)->nullable();
            $table->text('description')->nullable();
            $table->string('role', 40)->default('caretaker');
            $table->boolean('photo_required')->default(false);
            $table->string('input_type', 15)->default('check');
            $table->string('input_label', 80)->nullable();
            $table->string('priority', 10)->default('normal');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->dateTime('due_at')->nullable();
            $table->string('status', 15)->default('pending');           // pending | done | verified | skipped   (overdue is derived)
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('completed_at')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('value_text')->nullable();
            $table->decimal('value_number', 14, 3)->nullable();
            $table->boolean('pass_fail')->nullable();
            $table->string('remark')->nullable();
            $table->string('skip_reason')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable();
            $table->unsignedTinyInteger('score')->nullable();           // 1-5 given by the reviewer
            $table->string('review_note')->nullable();                  // why it was sent back
            $table->timestamps();

            $table->unique(['template_id', 'building_id', 'date']);
            $table->index(['building_id', 'date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_task_instances');
        Schema::dropIfExists('rental_task_templates');
    }
};

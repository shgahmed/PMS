<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // People who work on the site for a daily wage (not the contractor's own labour).
        Schema::create('cons_labour', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('phone', 30)->nullable();
            $table->string('skill', 30)->default('helper');            // mason | helper | carpenter | steel | plumber | electrician | painter | other
            $table->string('team', 60)->nullable();
            $table->decimal('daily_rate', 12, 2)->default(0);
            $table->date('joined_on')->nullable();
            $table->date('left_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 250)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'is_active']);
            $table->index(['project_id', 'skill']);
        });

        Schema::create('cons_labour_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->foreignId('labour_id')->constrained('cons_labour')->cascadeOnDelete();
            $table->date('date');
            $table->string('status', 10)->default('present');           // present | half | absent | holiday
            $table->decimal('overtime_hours', 5, 2)->default(0);
            $table->string('note', 120)->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['labour_id', 'date']);
            $table->index(['project_id', 'date']);
        });

        // A sheet of wages for a period (usually a week). Paid -> Core expense.
        Schema::create('cons_labour_payments', function (Blueprint $table) {
            $table->id();
            $table->string('pay_no', 30)->unique();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('status', 12)->default('draft');             // draft | paid | cancelled
            $table->decimal('total', 14, 2)->default(0);
            $table->date('paid_on')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('payment_method', 20)->nullable();           // cash | bank | mobile | cheque
            $table->string('signature_path')->nullable();
            $table->string('photo_path')->nullable();
            $table->unsignedBigInteger('expense_id')->nullable();
            $table->string('notes', 250)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_labour_payment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('cons_labour_payments')->cascadeOnDelete();
            $table->foreignId('labour_id')->constrained('cons_labour');
            $table->decimal('days_present', 6, 2)->default(0);
            $table->decimal('days_half', 6, 2)->default(0);
            $table->decimal('overtime_hours', 6, 2)->default(0);
            $table->decimal('daily_rate', 12, 2);
            $table->decimal('amount', 14, 2);
            $table->string('note', 120)->nullable();
        });

        // What happened on the site today.
        Schema::create('cons_daily_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('cons_projects')->cascadeOnDelete();
            $table->date('report_date');
            $table->string('weather', 12)->nullable();                  // sunny | cloudy | rainy | storm
            $table->text('work_done')->nullable();
            $table->unsignedSmallInteger('labour_count')->default(0);
            $table->string('labour_note', 250)->nullable();
            $table->text('material_note')->nullable();
            $table->text('issues')->nullable();
            $table->text('tomorrow_plan')->nullable();
            $table->string('status', 12)->default('draft');             // draft | submitted | reviewed | returned
            $table->foreignId('filled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 250)->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'report_date']);
            $table->index(['project_id', 'status']);
        });

        Schema::create('cons_report_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained('cons_daily_reports')->cascadeOnDelete();
            $table->string('path');
            $table->string('caption', 120)->nullable();
            $table->string('floor', 40)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cons_report_photos');
        Schema::dropIfExists('cons_daily_reports');
        Schema::dropIfExists('cons_labour_payment_lines');
        Schema::dropIfExists('cons_labour_payments');
        Schema::dropIfExists('cons_labour_attendance');
        Schema::dropIfExists('cons_labour');
    }
};

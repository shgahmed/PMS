<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lift, generator, pump, water tank, fire system ... things that need regular service.
        Schema::create('rental_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->string('code', 30)->nullable();
            $table->string('name', 150);
            $table->string('category', 20);                           // lift | generator | pump | tank | ac | fire | cctv | electrical | other
            $table->string('location', 120)->nullable();
            $table->string('brand', 80)->nullable();
            $table->string('model', 80)->nullable();
            $table->string('serial_no', 80)->nullable();
            $table->date('installed_on')->nullable();
            $table->date('warranty_until')->nullable();
            $table->foreignId('vendor_id')->nullable()->constrained('core_vendors')->nullOnDelete();   // who services it
            $table->string('status', 15)->default('active');          // active | under_repair | retired
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['building_id', 'status']);
        });

        // "Service the lift every 3 months", "clean the water tank every 6 months" ...
        Schema::create('rental_maintenance_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('rental_assets')->cascadeOnDelete();
            $table->string('title', 150);
            $table->unsignedSmallInteger('every');
            $table->string('unit', 6);                                // day | week | month | year
            $table->date('last_done_on')->nullable();
            $table->date('next_due_on');
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('est_cost', 14, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'next_due_on']);
        });

        Schema::create('rental_maintenance_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('rental_assets')->cascadeOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('rental_maintenance_schedules')->nullOnDelete();
            $table->string('type', 12)->default('preventive');        // preventive | repair
            $table->date('done_on');
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->decimal('cost', 14, 2)->default(0);
            $table->foreignId('expense_id')->nullable()->constrained('core_expenses')->nullOnDelete();
            $table->string('photo_path')->nullable();
            $table->timestamps();

            $table->index(['asset_id', 'done_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_maintenance_logs');
        Schema::dropIfExists('rental_maintenance_schedules');
        Schema::dropIfExists('rental_assets');
    }
};

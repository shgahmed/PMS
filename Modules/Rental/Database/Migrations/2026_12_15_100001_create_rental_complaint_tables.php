<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_complaints', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_no', 30)->unique();                       // CMP-2026-00001
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->foreignId('unit_id')->nullable()->constrained('rental_units')->nullOnDelete();   // null = common area
            $table->foreignId('tenant_id')->nullable()->constrained('rental_tenants')->nullOnDelete();
            $table->string('category', 20);                                  // plumbing | electrical | lift | ...
            $table->string('priority', 10)->default('normal');               // low | normal | high | urgent
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('source', 15)->default('staff');                  // staff | tenant | checklist
            // open | assigned | in_progress | resolved | closed | cancelled   ("overdue" is derived from due_at)
            $table->string('status', 15)->default('open');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('due_at')->nullable();                          // SLA deadline
            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->string('photo_path')->nullable();                        // reported problem (private disk)
            $table->string('resolved_photo_path')->nullable();               // after the fix (private disk)
            $table->decimal('cost', 12, 2)->nullable();                      // repair cost, mirrored in expense
            $table->foreignId('expense_id')->nullable()->constrained('core_expenses')->nullOnDelete();
            $table->boolean('is_repeat')->default(false);                    // same unit + category again within 60 days
            $table->unsignedSmallInteger('reopen_count')->default(0);
            $table->timestamps();

            $table->index(['building_id', 'status']);
            $table->index(['status', 'due_at']);
            $table->index('assigned_to');
            $table->index(['unit_id', 'category']);
        });

        Schema::create('rental_complaint_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('complaint_id')->constrained('rental_complaints')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 15);                                      // created | assigned | status | comment
            $table->string('from_status', 15)->nullable();
            $table->string('to_status', 15)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('complaint_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_complaint_events');
        Schema::dropIfExists('rental_complaints');
    }
};

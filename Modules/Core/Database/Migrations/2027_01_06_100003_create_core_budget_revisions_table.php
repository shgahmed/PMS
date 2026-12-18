<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A planned year of budget amounts waiting for Approvals before it replaces the live plan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_budget_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();
            $table->unsignedSmallInteger('year');
            $table->json('amounts'); // category_id => [month => amount]
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'building_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_budget_revisions');
    }
};

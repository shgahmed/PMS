<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who changed what, when. Written by the Auditable trait; never edited or deleted by the application.
        Schema::create('core_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor', 120)->nullable();            // "Tenant: Rahim", "system" (console / scheduler); null = the user
            $table->string('event', 15);                          // created | updated | deleted | restored
            $table->string('subject_type', 120);                  // model class
            $table->unsignedBigInteger('subject_id');
            $table->string('subject_label', 150)->nullable();     // INV-2026-00012, LS-0004, a name ...
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['building_id', 'created_at']);
            $table->index('user_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_audit_logs');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Person-based multi-step chain: each pending/approved row may name its assignee. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_approvals', function (Blueprint $table) {
            $table->foreignId('assignee_id')->nullable()->after('requested_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('core_approvals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assignee_id');
        });
    }
};

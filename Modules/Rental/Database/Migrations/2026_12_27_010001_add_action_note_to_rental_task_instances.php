<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Later follow-up on a Not OK check. The first note stays in remark. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_task_instances', function (Blueprint $table) {
            $table->string('action_note')->nullable()->after('remark');
        });
    }

    public function down(): void
    {
        Schema::table('rental_task_instances', function (Blueprint $table) {
            $table->dropColumn('action_note');
        });
    }
};

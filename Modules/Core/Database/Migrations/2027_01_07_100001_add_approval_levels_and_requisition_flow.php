<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Multi-step approvals (Department → Admin → Management) for purchase requisitions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_approvals', function (Blueprint $table) {
            $table->string('level', 30)->nullable()->after('type'); // department | admin | management
            $table->unsignedTinyInteger('step')->default(1)->after('level');
        });

        Schema::table('core_purchase_orders', function (Blueprint $table) {
            $table->string('approval_level', 30)->nullable()->after('status'); // current waiting level
        });

        // Existing PO approvals become single-step "management" for clarity.
        DB::table('core_approvals')->where('type', 'purchase_order')->whereNull('level')
            ->update(['type' => 'purchase_requisition', 'level' => 'management', 'step' => 1]);
    }

    public function down(): void
    {
        Schema::table('core_purchase_orders', function (Blueprint $table) {
            $table->dropColumn('approval_level');
        });
        Schema::table('core_approvals', function (Blueprint $table) {
            $table->dropColumn(['level', 'step']);
        });
    }
};

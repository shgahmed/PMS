<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Notice of move-out (from the tenant, or given to the tenant).
        Schema::table('rental_leases', function (Blueprint $table) {
            $table->date('notice_given_on')->nullable()->after('terminated_at');
            $table->date('planned_move_out')->nullable()->after('notice_given_on');
            $table->string('notice_note', 255)->nullable()->after('planned_move_out');
        });

        // Every change of rent: yearly increments and manual changes. The rent of a past month is read from here.
        Schema::create('rental_lease_rent_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained('rental_leases')->cascadeOnDelete();
            $table->date('effective_on');
            $table->decimal('old_rent', 14, 2);
            $table->decimal('new_rent', 14, 2);
            $table->decimal('pct', 6, 2)->nullable();
            $table->string('kind', 12)->default('manual');   // increment | manual
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lease_id', 'effective_on']);
        });

        // The final account when a tenant leaves.
        Schema::create('rental_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->unique()->constrained('rental_leases')->cascadeOnDelete();
            $table->date('move_out_on');
            $table->decimal('deposit_held', 14, 2)->default(0);
            $table->decimal('dues_total', 14, 2)->default(0);        // unpaid bills at move-out
            $table->decimal('dues_paid_from_deposit', 14, 2)->default(0);
            $table->decimal('dues_left', 14, 2)->default(0);         // bills the deposit could not cover
            $table->decimal('deductions_total', 14, 2)->default(0);  // damages, cleaning ...
            $table->decimal('deductions_from_deposit', 14, 2)->default(0);
            $table->decimal('shortfall', 14, 2)->default(0);         // deductions beyond the deposit, to collect
            $table->decimal('refund', 14, 2)->default(0);
            $table->string('refund_method', 20)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('rental_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_id')->constrained('rental_settlements')->cascadeOnDelete();
            $table->string('kind', 12)->default('damage');   // damage | cleaning | utility | other
            $table->string('description', 255);
            $table->decimal('amount', 14, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_settlement_lines');
        Schema::dropIfExists('rental_settlements');
        Schema::dropIfExists('rental_lease_rent_changes');
        Schema::table('rental_leases', function (Blueprint $table) {
            $table->dropColumn(['notice_given_on', 'planned_move_out', 'notice_note']);
        });
    }
};

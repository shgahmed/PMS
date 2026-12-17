<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_leases', function (Blueprint $table) {
            $table->id();
            $table->string('lease_no', 30)->unique();
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->foreignId('unit_id')->constrained('rental_units');
            $table->foreignId('tenant_id')->constrained('rental_tenants');
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('rent', 12, 2);
            $table->decimal('service_charge', 12, 2)->default(0);
            $table->decimal('advance_amount', 12, 2)->default(0);
            $table->string('advance_adjust_rule', 30)->nullable();      // monthly_deduct | refund_on_exit
            $table->decimal('increment_pct', 5, 2)->default(0);
            $table->unsignedSmallInteger('increment_cycle_months')->default(12);
            $table->date('next_increment_date')->nullable();
            $table->unsignedTinyInteger('due_day')->default(5);
            $table->unsignedTinyInteger('grace_days')->default(0);
            $table->json('late_fee_rule')->nullable();                  // {type: flat|percent|per_day, value: n}
            $table->unsignedSmallInteger('notice_period_days')->default(60);
            $table->string('status', 15)->default('active');            // draft | active | expired | terminated | renewed
            $table->foreignId('parent_lease_id')->nullable()->constrained('rental_leases');
            $table->string('doc_url')->nullable();
            $table->date('terminated_at')->nullable();
            $table->string('termination_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['unit_id', 'status']);
            $table->index('tenant_id');
            $table->index('end_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_leases');
    }
};

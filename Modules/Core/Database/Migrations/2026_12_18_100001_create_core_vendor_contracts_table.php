<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_vendor_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('core_vendors')->cascadeOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();   // null = head office / all buildings
            $table->string('type', 20)->default('amc');   // amc | service | supply | insurance | license | lease | other
            $table->string('title', 150);
            $table->string('contract_no', 60)->nullable();
            $table->date('start_on');
            $table->date('end_on')->nullable();            // null = open-ended
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('billing_cycle', 15)->default('yearly');   // one_time | monthly | quarterly | half_yearly | yearly
            $table->unsignedSmallInteger('remind_days')->default(30);
            $table->string('file_path')->nullable();       // private disk
            $table->string('status', 15)->default('active');   // active | terminated
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'end_on']);
            $table->index('building_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_vendor_contracts');
    }
};

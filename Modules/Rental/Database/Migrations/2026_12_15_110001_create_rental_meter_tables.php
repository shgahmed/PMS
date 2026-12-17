<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_meters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->constrained('core_buildings');
            $table->foreignId('unit_id')->nullable()->constrained('rental_units')->nullOnDelete();   // a tenant's sub-meter; null for main / common meters
            $table->string('type', 15);                                      // electricity | gas | water
            $table->string('name', 100)->nullable();                         // "Main", "Pump", "Lift" ...
            $table->string('meter_no', 40);
            $table->boolean('is_main')->default(false);                      // the building's incoming meter (utility company bill)
            $table->boolean('is_billable')->default(true);                   // false: common-area meter, never charged to a tenant
            $table->decimal('multiplier', 8, 3)->default(1);                 // CT ratio etc.
            $table->unsignedTinyInteger('digits')->default(6);               // dial digits, to detect roll-over
            $table->decimal('initial_reading', 14, 3)->default(0);
            $table->date('installed_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['building_id', 'type', 'meter_no']);
            $table->index('unit_id');
        });

        Schema::create('rental_meter_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meter_id')->constrained('rental_meters')->cascadeOnDelete();
            $table->char('billing_month', 7);                                // the month this reading is billed in (YYYY-MM)
            $table->date('reading_date');
            $table->decimal('reading', 14, 3);
            $table->decimal('previous_reading', 14, 3);
            $table->decimal('consumption', 14, 3);                           // units used (multiplier and roll-over applied)
            $table->string('special', 10)->nullable();                       // rollover | replaced
            $table->string('flag', 10)->nullable();                          // high | zero  (needs a second look)
            $table->string('photo_path')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['meter_id', 'billing_month']);
        });

        Schema::create('rental_utility_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->cascadeOnDelete();   // null = every building
            $table->string('type', 15);
            $table->string('mode', 10)->default('flat');                     // flat | slab
            $table->decimal('rate', 12, 4)->default(0);                      // per unit (flat)
            $table->json('slabs')->nullable();                               // [{up_to: 75, rate: 4.19}, ..., {up_to: null, rate: 11.46}]
            $table->decimal('service_charge', 12, 2)->default(0);            // fixed amount added to every bill
            $table->decimal('min_charge', 12, 2)->default(0);                // the usage part is never below this
            $table->decimal('vat_pct', 5, 2)->default(0);
            $table->date('effective_from');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'effective_from']);
        });

        Schema::table('rental_bill_items', function (Blueprint $table) {
            $table->unsignedBigInteger('meter_reading_id')->nullable()->after('ref_bill_id')->index();   // utility item: the reading it bills
        });
    }

    public function down(): void
    {
        Schema::table('rental_bill_items', function (Blueprint $table) {
            $table->dropColumn('meter_reading_id');
        });
        Schema::dropIfExists('rental_utility_rates');
        Schema::dropIfExists('rental_meter_readings');
        Schema::dropIfExists('rental_meters');
    }
};

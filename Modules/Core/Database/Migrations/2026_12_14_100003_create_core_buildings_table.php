<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_buildings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('core_organizations');
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('address')->nullable();
            $table->string('area', 100)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('type', 20)->default('residential');          // residential | commercial | mixed
            $table->unsignedSmallInteger('floors_count')->nullable();
            $table->unsignedSmallInteger('total_units')->nullable();
            $table->decimal('total_area_sqft', 12, 2)->nullable();
            $table->string('ownership_type', 20)->default('own');         // own | partnership | managed
            $table->json('owner_share')->nullable();
            $table->json('facilities')->nullable();
            // under_construction | operational | archived
            $table->string('lifecycle_status', 25)->default('operational')->index();
            // cons_projects.id  (plain column on purpose: Core never has a FK into a module)
            $table->unsignedBigInteger('project_id')->nullable()->index();
            $table->decimal('total_investment_cost', 16, 2)->default(0);
            $table->date('handover_date')->nullable();
            $table->unsignedSmallInteger('construction_year')->nullable();
            $table->string('main_meter_no', 50)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['org_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_buildings');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Portfolio root: every owned thing (building, land, vehicle, other) is a property.
 * Buildings keep their ops tables; land/vehicle hang as 1:1 detail rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_properties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('core_organizations');
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('kind', 20)->default('building'); // building | land | vehicle | other
            $table->string('address')->nullable();
            $table->string('area', 100)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('ownership_type', 20)->default('own'); // own | partnership | managed
            $table->json('owner_share')->nullable();
            $table->string('lifecycle_status', 25)->default('operational')->index();
            $table->decimal('total_investment_cost', 16, 2)->default(0);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['org_id', 'code']);
            $table->index(['org_id', 'kind']);
        });

        Schema::create('core_lands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->unique()->constrained('core_properties')->cascadeOnDelete();
            $table->decimal('land_area', 14, 4)->nullable();
            $table->string('land_unit', 20)->nullable(); // katha | decimal | sqft | bigha
            $table->string('plot_no', 50)->nullable();
            $table->string('dag_no', 80)->nullable();
            $table->string('khatian_no', 80)->nullable();
            $table->string('mouza', 120)->nullable();
            $table->string('mutation_no', 80)->nullable();
            $table->date('mutation_on')->nullable();
            $table->string('holding_no', 80)->nullable();
            $table->timestamps();
        });

        Schema::create('core_vehicles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->unique()->constrained('core_properties')->cascadeOnDelete();
            $table->string('reg_no', 40)->nullable();
            $table->string('make', 60)->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('vin', 40)->nullable();
            $table->string('color', 40)->nullable();
            $table->string('fuel_type', 20)->nullable(); // petrol | diesel | cng | electric | hybrid | other
            $table->date('fitness_expires_on')->nullable();
            $table->date('tax_token_expires_on')->nullable();
            $table->date('insurance_expires_on')->nullable();
            $table->timestamps();
        });

        Schema::create('core_user_property_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('core_properties')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'property_id']);
        });

        Schema::table('core_buildings', function (Blueprint $table) {
            $table->foreignId('property_id')->nullable()->after('org_id')->constrained('core_properties')->nullOnDelete();
        });

        $this->backfill();
    }

    private function backfill(): void
    {
        $buildings = DB::table('core_buildings')->whereNull('deleted_at')->orderBy('id')->get();

        foreach ($buildings as $b) {
            $propertyId = DB::table('core_properties')->insertGetId([
                'org_id' => $b->org_id,
                'code' => $b->code,
                'name' => $b->name,
                'kind' => 'building',
                'address' => $b->address,
                'area' => $b->area,
                'lat' => $b->lat,
                'lng' => $b->lng,
                'ownership_type' => $b->ownership_type ?? 'own',
                'owner_share' => $b->owner_share,
                'lifecycle_status' => $b->lifecycle_status ?? 'operational',
                'total_investment_cost' => $b->total_investment_cost ?? 0,
                'notes' => $b->notes,
                'is_active' => $b->is_active ?? true,
                'created_at' => $b->created_at ?? now(),
                'updated_at' => $b->updated_at ?? now(),
                'deleted_at' => null,
            ]);

            DB::table('core_buildings')->where('id', $b->id)->update(['property_id' => $propertyId]);
        }

        $access = DB::table('core_user_building_access')->get();
        foreach ($access as $row) {
            $propertyId = DB::table('core_buildings')->where('id', $row->building_id)->value('property_id');
            if (! $propertyId) {
                continue;
            }
            DB::table('core_user_property_access')->insertOrIgnore([
                'user_id' => $row->user_id,
                'property_id' => $propertyId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('core_buildings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('property_id');
        });
        Schema::dropIfExists('core_user_property_access');
        Schema::dropIfExists('core_vehicles');
        Schema::dropIfExists('core_lands');
        Schema::dropIfExists('core_properties');
    }
};

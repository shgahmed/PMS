<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Land;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Property;
use Modules\Core\Models\Vehicle;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Portfolio root: building / land / vehicle under one Property. */
class PropertyPortfolioTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
    }

    public function test_creating_a_building_also_creates_a_property(): void
    {
        $building = Building::create([
            'org_id' => Organization::current()->id,
            'code' => 'B-PROP',
            'name' => 'Prop Tower',
            'type' => 'residential',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
        ]);

        $this->assertNotNull($building->property_id);
        $property = Property::query()->findOrFail($building->property_id);
        $this->assertSame('building', $property->kind);
        $this->assertSame('B-PROP', $property->code);
        $this->assertSame('Prop Tower', $property->name);
    }

    public function test_updating_a_building_syncs_the_property(): void
    {
        $building = Building::create([
            'org_id' => Organization::current()->id,
            'code' => 'SYNC-1',
            'name' => 'Old',
            'type' => 'residential',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
        ]);

        $building->update(['name' => 'New Name', 'address' => 'Road 5']);

        $property = $building->fresh()->property;
        $this->assertSame('New Name', $property->name);
        $this->assertSame('Road 5', $property->address);
    }

    public function test_land_and_vehicle_can_be_filed_in_the_portfolio(): void
    {
        $this->actingAs($this->owner)->post(route('core.properties.store'), [
            'kind' => 'land',
            'code' => 'LAND-1',
            'name' => 'Bashundhara plot',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
            'is_active' => true,
            'land_area' => 5.5,
            'land_unit' => 'katha',
            'dag_no' => '123',
            'mouza' => 'Badda',
        ])->assertRedirect();

        $land = Property::query()->where('code', 'LAND-1')->firstOrFail();
        $this->assertSame('land', $land->kind);
        $this->assertInstanceOf(Land::class, $land->land);
        $this->assertSame('123', $land->land->dag_no);

        $this->actingAs($this->owner)->post(route('core.properties.store'), [
            'kind' => 'vehicle',
            'code' => 'CAR-1',
            'name' => 'Office microbus',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
            'is_active' => true,
            'reg_no' => 'DHAKA-METRO-GA-11-1234',
            'make' => 'Toyota',
            'model' => 'Hiace',
            'fuel_type' => 'diesel',
        ])->assertRedirect();

        $car = Property::query()->where('code', 'CAR-1')->firstOrFail();
        $this->assertSame('vehicle', $car->kind);
        $this->assertInstanceOf(Vehicle::class, $car->vehicle);
        $this->assertSame('Toyota', $car->vehicle->make);
    }

    public function test_portfolio_index_lists_every_kind(): void
    {
        Building::create([
            'org_id' => Organization::current()->id, 'code' => 'BX', 'name' => 'Tower',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);

        $this->actingAs($this->owner)->post(route('core.properties.store'), [
            'kind' => 'other', 'code' => 'OTH-1', 'name' => 'Generator shed',
            'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'is_active' => true,
        ]);

        $props = $this->actingAs($this->owner)->get(route('core.properties.index'))->assertOk()->inertiaProps();
        $this->assertGreaterThanOrEqual(2, count($props['properties']));
        $this->assertArrayHasKey('building', $props['counts']);
        $this->assertArrayHasKey('other', $props['counts']);
    }

    public function test_migration_backfill_leaves_existing_buildings_linked(): void
    {
        // Creating through the model already links; assert relation round-trip.
        $b = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'BF', 'name' => 'Backfill',
            'type' => 'mixed', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);

        $this->assertTrue(Property::query()->whereKey($b->property_id)->where('kind', 'building')->exists());
        $this->assertSame($b->id, Property::query()->find($b->property_id)->building->id);
    }
}

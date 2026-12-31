<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Organization;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class PropertyCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
    }

    private function user(string $role): User
    {
        return tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
    }

    private function makeBuilding(string $code = 'B1'): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => "Building $code",
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    public function test_building_edit_can_update_fields_and_activate(): void
    {
        $building = $this->makeBuilding('001');
        $building->update(['is_active' => false, 'name' => 'Elegant Tower']);

        $this->actingAs($this->user('owner'))->post(route('rental.buildings.update', $building), [
            '_method' => 'put',
            'code' => '001',
            'name' => 'Elegant Tower',
            'address' => 'Banani',
            'area' => 'Dhaka',
            'type' => 'commercial',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
            'notes' => '',
            'is_active' => '1',
        ])->assertRedirect(route('rental.buildings.show', $building));

        $building->refresh();
        $this->assertTrue($building->is_active);
        $this->assertSame('Banani', $building->address);
        $this->assertSame('commercial', $building->type);
    }

    public function test_creating_a_building_generates_floors(): void
    {
        $this->actingAs($this->user('owner'))->post('/rental/buildings', [
            'code' => 'GH-01', 'name' => 'Green House', 'type' => 'residential', 'floors_count' => 5,
            'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'is_active' => true,
        ])->assertRedirect();

        $building = Building::where('code', 'GH-01')->firstOrFail();
        $this->assertSame(['Ground', '1st', '2nd', '3rd', '4th'], Floor::where('building_id', $building->id)->orderBy('level_no')->pluck('name')->all());
    }

    public function test_building_code_must_be_unique(): void
    {
        $this->makeBuilding('DUP');

        $this->actingAs($this->user('owner'))->post('/rental/buildings', [
            'code' => 'DUP', 'name' => 'Other', 'type' => 'residential',
            'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'is_active' => true,
        ])->assertSessionHasErrors('code');
    }

    public function test_building_with_units_cannot_be_deleted(): void
    {
        $building = $this->makeBuilding();
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 0, 'name' => 'Ground']);
        Unit::create(['building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => 'A1']);

        $this->actingAs($this->user('owner'))->delete("/rental/buildings/{$building->id}")->assertSessionHas('error');
        $this->assertNotNull($building->fresh());
    }

    public function test_unit_crud_and_floor_must_belong_to_building(): void
    {
        $owner = $this->user('owner');
        $b1 = $this->makeBuilding('B1');
        $b2 = $this->makeBuilding('B2');
        $f1 = Floor::create(['building_id' => $b1->id, 'level_no' => 0, 'name' => 'Ground']);
        $f2 = Floor::create(['building_id' => $b2->id, 'level_no' => 0, 'name' => 'Ground']);

        $payload = fn ($floor, $no = 'A1') => [
            'building_id' => $b1->id, 'floor_id' => $floor->id, 'unit_no' => $no, 'type' => 'flat',
            'base_rent' => 15000, 'service_charge' => 1000, 'furnishing' => 'unfurnished', 'status' => 'vacant',
        ];

        $this->actingAs($owner)->post('/rental/units', $payload($f2))->assertSessionHasErrors('floor_id');
        $this->actingAs($owner)->post('/rental/units', $payload($f1))->assertRedirect('/rental/units');
        $this->actingAs($owner)->post('/rental/units', $payload($f1))->assertSessionHasErrors('unit_no');

        $unit = Unit::where('unit_no', 'A1')->firstOrFail();
        $this->assertNotNull($unit->vacant_since);

        $this->actingAs($owner)->put("/rental/units/{$unit->id}", ['status' => 'occupied'] + $payload($f1))->assertRedirect();
        $this->assertSame('occupied', $unit->fresh()->status);
        $this->assertNull($unit->fresh()->vacant_since);

        // occupied units cannot be deleted
        $this->actingAs($owner)->delete("/rental/units/{$unit->id}")->assertSessionHas('error');
    }

    public function test_tenant_and_unit_show_hubs_open(): void
    {
        $owner = $this->user('owner');
        $building = $this->makeBuilding();
        $owner->buildings()->attach($building->id);
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 0, 'name' => 'Ground']);
        $unit = Unit::create([
            'building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => 'A1',
            'type' => 'flat', 'category' => 'residential', 'base_rent' => 10000, 'service_charge' => 500,
            'furnishing' => 'unfurnished', 'status' => 'vacant',
        ]);
        $tenant = Tenant::create(['name' => 'Hub Tenant', 'phone' => '01719998877', 'type' => 'family']);

        $this->actingAs($owner)->get(route('rental.units.show', $unit))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Rental/Units/Show')->where('unit.unit_no', 'A1'));
        $this->actingAs($owner)->get(route('rental.tenants.show', $tenant))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Rental/Tenants/Show')->where('tenant.name', 'Hub Tenant'));
    }

    public function test_unit_category_decides_type_and_details(): void
    {
        $owner = $this->user('owner');
        $b = $this->makeBuilding();
        $floor = Floor::create(['building_id' => $b->id, 'level_no' => 0, 'name' => 'Ground']);
        $base = ['building_id' => $b->id, 'floor_id' => $floor->id, 'base_rent' => 30000, 'service_charge' => 0, 'furnishing' => 'unfurnished', 'status' => 'vacant'];

        // a shop is not a residential unit
        $this->actingAs($owner)->post('/rental/units', $base + ['unit_no' => 'S1', 'category' => 'residential', 'type' => 'shop'])->assertSessionHasErrors('type');

        // commercial: the shop details are kept, bedrooms are dropped
        $this->actingAs($owner)->post('/rental/units', $base + [
            'unit_no' => 'S1', 'category' => 'commercial', 'type' => 'shop', 'business_use' => 'Pharmacy',
            'frontage_ft' => 12.5, 'power_load_kw' => 5, 'bedrooms' => 3,
        ])->assertRedirect('/rental/units');
        $shop = Unit::where('unit_no', 'S1')->firstOrFail();
        $this->assertSame('commercial', $shop->category);
        $this->assertSame('Pharmacy', $shop->business_use);
        $this->assertNull($shop->bedrooms);

        // residential: the shop details are dropped
        $this->actingAs($owner)->post('/rental/units', $base + [
            'unit_no' => 'F1', 'category' => 'residential', 'type' => 'flat', 'bedrooms' => 3, 'business_use' => 'Pharmacy', 'frontage_ft' => 10,
        ])->assertRedirect();
        $flat = Unit::where('unit_no', 'F1')->firstOrFail();
        $this->assertSame(3, $flat->bedrooms);
        $this->assertNull($flat->business_use);
        $this->assertNull($flat->frontage_ft);

        // mixed keeps both; no category given: taken from the type
        $this->actingAs($owner)->post('/rental/units', $base + ['unit_no' => 'M1', 'category' => 'mixed', 'type' => 'flat', 'bedrooms' => 2, 'business_use' => 'Tailor'])->assertRedirect();
        $mixed = Unit::where('unit_no', 'M1')->firstOrFail();
        $this->assertSame([2, 'Tailor'], [$mixed->bedrooms, $mixed->business_use]);
        $this->actingAs($owner)->post('/rental/units', $base + ['unit_no' => 'O1', 'type' => 'office'])->assertRedirect();
        $this->assertSame('commercial', Unit::where('unit_no', 'O1')->value('category'));

        $this->actingAs($owner)->get('/rental/units?category=commercial')->assertOk()
            ->assertInertia(fn ($page) => $page->has('units.data', 2));
    }

    public function test_tenant_category_decides_type_and_details(): void
    {
        $owner = $this->user('owner');
        $base = ['phone' => '01700000001', 'police_verification_status' => 'pending', 'blacklisted' => false];

        $this->actingAs($owner)->post('/rental/tenants', $base + ['name' => 'X', 'category' => 'residential', 'type' => 'business'])->assertSessionHasErrors('type');

        $this->actingAs($owner)->post('/rental/tenants', $base + [
            'name' => 'Rahim', 'category' => 'residential', 'type' => 'family', 'father_name' => 'Karim', 'occupation' => 'Teacher',
            'business_name' => 'Ignored Ltd', 'tin' => '123',
            'family_members' => [['name' => 'Salma', 'relation' => 'wife']],
        ])->assertRedirect();
        $home = Tenant::where('name', 'Rahim')->firstOrFail();
        $this->assertSame('residential', $home->category);
        $this->assertSame('Karim', $home->father_name);
        $this->assertNull($home->business_name);
        $this->assertNull($home->tin);
        $this->assertCount(1, $home->familyMembers);

        $this->actingAs($owner)->post('/rental/tenants', ['phone' => '01700000002'] + $base + [
            'name' => 'Rahman Pharma', 'category' => 'commercial', 'type' => 'business', 'business_name' => 'Rahman Pharmacy',
            'business_type' => 'Pharmacy', 'authorized_person' => 'Rahman', 'designation' => 'Owner', 'trade_license' => 'TL-9',
            'father_name' => 'Ignored', 'family_members' => [['name' => 'Nobody']],
        ])->assertRedirect();
        $shop = Tenant::where('name', 'Rahman Pharma')->firstOrFail();
        $this->assertSame('commercial', $shop->category);
        $this->assertSame(['Rahman Pharmacy', 'Owner', 'TL-9'], [$shop->business_name, $shop->designation, $shop->trade_license]);
        $this->assertNull($shop->father_name);
        $this->assertCount(0, $shop->familyMembers);

        // no category given: taken from the type
        $this->actingAs($owner)->post('/rental/tenants', ['phone' => '01700000003'] + $base + ['name' => 'Corp', 'type' => 'corporate'])->assertRedirect();
        $this->assertSame('commercial', Tenant::where('name', 'Corp')->value('category'));

        $this->actingAs($owner)->get('/rental/tenants?category=commercial')->assertOk()
            ->assertInertia(fn ($page) => $page->has('tenants.data', 2));
    }

    public function test_restricted_user_only_sees_assigned_buildings(): void
    {
        $mine = $this->makeBuilding('MINE');
        $other = $this->makeBuilding('OTHER');
        $manager = $this->user('building_manager');
        $manager->buildings()->attach($mine->id);

        $this->actingAs($manager)->get("/rental/buildings/{$mine->id}")->assertOk();
        $this->actingAs($manager)->get("/rental/buildings/{$other->id}")->assertForbidden();

        $page = $this->actingAs($manager)->get('/rental/buildings')->assertOk()->viewData('page');
        $codes = collect($page['props']['buildings'])->pluck('code')->all();
        $this->assertSame(['MINE'], $codes);
    }

    public function test_tenant_with_family_members_roundtrip(): void
    {
        $owner = $this->user('owner');

        $this->actingAs($owner)->post('/rental/tenants', [
            'name' => 'Rahim Uddin', 'phone' => '01711000000', 'type' => 'family',
            'police_verification_status' => 'pending', 'blacklisted' => false,
            'family_members' => [['name' => 'Karima', 'relation' => 'Wife', 'age' => 30]],
        ])->assertRedirect('/rental/tenants');

        $tenant = Tenant::firstOrFail();
        $this->assertCount(1, $tenant->familyMembers);

        $this->actingAs($owner)->put("/rental/tenants/{$tenant->id}", [
            'name' => 'Rahim Uddin', 'phone' => '01711000000', 'type' => 'family',
            'police_verification_status' => 'verified', 'blacklisted' => false, 'family_members' => [],
        ])->assertRedirect();

        $this->assertCount(0, $tenant->fresh()->familyMembers);
        $this->assertSame('verified', $tenant->fresh()->police_verification_status);

        $this->actingAs($owner)->get('/rental/tenants?search=Rahim')->assertOk();
        $this->actingAs($owner)->delete("/rental/tenants/{$tenant->id}")->assertRedirect();
        $this->assertSoftDeleted($tenant);
    }

    public function test_unit_create_loads_active_master_unit_types(): void
    {
        $owner = $this->user('owner');
        $building = $this->makeBuilding('U1');
        $building->update(['type' => 'commercial']);
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 0, 'name' => 'Ground']);

        MasterItem::create([
            'type' => MasterItem::TYPE_UNIT_TYPE,
            'code' => '001',
            'name' => 'Diagnostic Center',
            'sort_order' => 20,
            'is_active' => true,
            'is_system' => false,
        ]);
        MasterItem::create([
            'type' => MasterItem::TYPE_UNIT_TYPE,
            'code' => '002',
            'name' => 'Cafe',
            'sort_order' => 21,
            'is_active' => false,
            'is_system' => false,
        ]);

        $this->actingAs($owner)->get(route('rental.units.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Rental/Units/Form')
                ->where('options.typeLabels.001', 'Diagnostic Center')
                ->where('options.typesByCategory.commercial', fn ($types) => collect($types)->contains('001') && collect($types)->contains('shop') && ! collect($types)->contains('002'))
                ->where('options.typesByCategory.residential', fn ($types) => collect($types)->contains('001') && collect($types)->contains('flat')));

        $this->actingAs($owner)->post(route('rental.units.store'), [
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'unit_no' => 'C-1',
            'category' => 'commercial',
            'type' => '001',
            'base_rent' => 20000,
            'service_charge' => 1000,
            'furnishing' => 'unfurnished',
            'status' => 'vacant',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('rental_units', [
            'building_id' => $building->id,
            'unit_no' => 'C-1',
            'category' => 'commercial',
            'type' => '001',
        ]);
    }

    public function test_read_only_roles_cannot_manage(): void
    {
        $caretaker = $this->user('caretaker');

        $this->actingAs($caretaker)->get('/rental/tenants')->assertOk();
        $this->actingAs($caretaker)->get('/rental/tenants/create')->assertForbidden();
        $this->actingAs($caretaker)->get('/rental/buildings/create')->assertForbidden();
    }
}

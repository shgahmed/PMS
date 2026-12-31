<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Property;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class ImportExportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        MasterItem::query()->firstOrCreate(
            ['type' => MasterItem::TYPE_PROPERTY_CATEGORY, 'code' => 'machine'],
            ['name' => 'Machine', 'sort_order' => 5, 'is_active' => true, 'is_system' => false],
        );
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('import.csv', $content);
    }

    private function uploadAndCommit(string $previewRoute, string $commitRoute, string $type, string $content): void
    {
        $response = $this->actingAs($this->owner)->post(route($previewRoute, $type), ['file' => $this->csv($content)]);
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->actingAs($this->owner)->get($location)->assertOk()
            ->assertInertia(fn ($page) => $page->where('type', $type)->where('preview.missing', [])->where('preview.unknown', [])->where('preview.bad', 0));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $commit = $this->actingAs($this->owner)->post(route($commitRoute, $type), ['token' => $query['token']])->assertSessionHas('success');
        $this->actingAs($this->owner)->get((string) $commit->headers->get('Location'))->assertOk();
    }

    public function test_list_pages_report_import_and_export_permissions(): void
    {
        $this->actingAs($this->owner)->get(route('rental.tenants.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('canImport', true)->where('canExport', true));
        $this->actingAs($this->owner)->get(route('rental.units.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('canImport', true)->where('canExport', true));
        $this->actingAs($this->owner)->get(route('rental.buildings.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('canImport', true)->where('canExport', true));

        $this->actingAs($this->owner)->get(route('core.properties.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('landTransfer.import', true)->where('landTransfer.export', true));
        $this->actingAs($this->owner)->get(route('core.properties.create', ['kind' => 'land']))->assertOk()
            ->assertInertia(fn ($page) => $page->missing('transfer.land'));

        foreach (['vehicle', 'machine'] as $kind) {
            $this->actingAs($this->owner)->get(route('core.properties.create', ['kind' => $kind]))->assertOk()
                ->assertInertia(fn ($page) => $page->where("transfer.$kind.import", true)->where("transfer.$kind.export", true));
        }
    }

    public function test_tenant_and_unit_exports_use_the_import_columns_and_existing_data(): void
    {
        Tenant::create(['name' => 'Export Tenant', 'phone' => '01712340000', 'type' => 'family', 'nid' => '9988']);
        $building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'EXP-B', 'name' => 'Export building',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 2, 'name' => '2nd']);
        Unit::create([
            'building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => '2A', 'type' => 'flat',
            'base_rent' => 12000, 'service_charge' => 500, 'furnishing' => 'unfurnished', 'status' => 'vacant',
        ]);

        $tenants = $this->actingAs($this->owner)->get(route('rental.import.export', 'tenants'))->assertOk()->streamedContent();
        $this->assertStringContainsString('name,phone,type,nid', $tenants);
        $this->assertStringContainsString('Export Tenant', $tenants);
        $this->assertStringContainsString('01712340000', $tenants);

        $units = $this->actingAs($this->owner)->get(route('rental.import.export', 'units'))->assertOk()->streamedContent();
        $this->assertStringContainsString('building_code,floor,unit_no', $units);
        $this->assertStringContainsString('EXP-B,2,2A', $units);
    }

    public function test_buildings_can_be_exported_and_imported(): void
    {
        Building::create([
            'org_id' => Organization::current()->id, 'code' => 'OLD-B', 'name' => 'Old building',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'floors_count' => 2,
        ]);

        $csv = $this->actingAs($this->owner)->get(route('rental.import.export', 'buildings'))->assertOk()->streamedContent();
        $this->assertStringContainsString('code,name,address,area,type,floors_count', $csv);
        $this->assertStringContainsString('OLD-B', $csv);

        $this->actingAs($this->owner)->get(route('rental.import.show', 'buildings'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rental/Import/Index')->where('type', 'buildings'));

        $this->uploadAndCommit('rental.import.preview', 'rental.import.commit', 'buildings',
            "code,name,type,floors_count,ownership_type,lifecycle_status,is_active\nNEW-B,New building,residential,2,own,operational,1\n");

        $building = Building::query()->where('code', 'NEW-B')->firstOrFail();
        $this->assertSame('New building', $building->name);
        $this->assertSame(2, Floor::query()->where('building_id', $building->id)->count());
        $this->assertNotNull($building->property_id);
    }

    public function test_land_vehicle_and_machine_can_be_exported_and_imported(): void
    {
        $cases = [
            'land' => ["code,name,ownership_type,lifecycle_status,land_area,land_unit,mouza,is_active\nLAND-IMP,Imported land,own,operational,4,katha,Mirpur,1\n", 'Imported land'],
            'vehicle' => ["code,name,ownership_type,lifecycle_status,reg_no,make,is_active\nVEH-IMP,Imported vehicle,own,operational,DHAKA-1,Toyota,1\n", 'Imported vehicle'],
            'machine' => ["code,name,address,area,ownership_type,lifecycle_status,total_investment_cost,notes,is_active\nMAC-IMP,Imported machine,Floor A,Gazipur,own,operational,5000000,Stock,1\nMAC-OFF,Damaged machine,B,,own,operational,60000000,Damage,0\n", 'Imported machine'],
        ];

        foreach ($cases as $kind => [$content, $name]) {
            $this->actingAs($this->owner)->get(route('core.import.show', $kind))->assertOk()
                ->assertInertia(fn ($page) => $page->component('Rental/Import/Index')->where('type', $kind)->where('routePrefix', 'core.import'));

            $this->uploadAndCommit('core.import.preview', 'core.import.commit', $kind, $content);
            $property = Property::query()->where('name', $name)->firstOrFail();
            $this->assertSame($kind, $property->kind);

            $csv = $this->actingAs($this->owner)->get(route('core.import.export', $kind))->assertOk()->streamedContent();
            $this->assertStringContainsString('code,name', $csv);
            $this->assertStringContainsString($name, $csv);
        }

        $land = Property::query()->where('code', 'LAND-IMP')->firstOrFail()->load('land');
        $this->assertSame('Mirpur', $land->land?->mouza);
        $vehicle = Property::query()->where('code', 'VEH-IMP')->firstOrFail()->load('vehicle');
        $this->assertSame('DHAKA-1', $vehicle->vehicle?->reg_no);
        $machine = Property::query()->where('code', 'MAC-IMP')->firstOrFail();
        $this->assertSame('Floor A', $machine->address);
        $this->assertSame('Gazipur', $machine->area);
        $this->assertFalse((bool) Property::query()->where('code', 'MAC-OFF')->firstOrFail()->is_active);
    }

    public function test_import_and_export_buttons_follow_their_own_user_permissions(): void
    {
        $user = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $user->givePermissionTo('rental.tenants.view');

        $this->actingAs($user)->get(route('rental.import.show', 'tenants'))->assertForbidden();
        $this->actingAs($user)->get(route('rental.import.export', 'tenants'))->assertForbidden();
        $this->actingAs($user)->get(route('core.import.export', 'land'))->assertForbidden();

        $user->givePermissionTo(['rental.tenants.export', 'core.properties.export_land']);
        $user->forgetCachedPermissions();

        $this->actingAs($user)->get(route('rental.import.export', 'tenants'))->assertOk();
        $this->actingAs($user)->get(route('rental.import.show', 'tenants'))->assertForbidden();
        $this->actingAs($user)->get(route('core.import.export', 'land'))->assertOk();
        $this->actingAs($user)->get(route('core.import.show', 'land'))->assertForbidden();

        $this->actingAs($user)->get(route('rental.tenants.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('canImport', false)->where('canExport', true));
    }

    public function test_permission_pages_include_import_and_export_permissions(): void
    {
        $names = \Modules\Core\Support\PermissionCatalog::all();
        foreach ([
            'rental.units.import', 'rental.units.export',
            'rental.tenants.import', 'rental.tenants.export',
            'rental.buildings.import', 'rental.buildings.export',
            'core.properties.import_land', 'core.properties.export_land',
            'core.properties.import_vehicle', 'core.properties.export_vehicle',
            'core.properties.import_machine', 'core.properties.export_machine',
        ] as $permission) {
            $this->assertContains($permission, $names);
            $this->assertDatabaseHas('permissions', ['name' => $permission]);
        }
    }
}

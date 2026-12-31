<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Property;
use Modules\Core\Models\PropertyDocument;
use Modules\Core\Models\UserPermissionOverride;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class AttachedDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        Storage::fake('local');

        MasterItem::query()->firstOrCreate(
            ['type' => MasterItem::TYPE_PROPERTY_CATEGORY, 'code' => 'machine'],
            ['name' => 'Machine', 'sort_order' => 5, 'is_active' => true, 'is_system' => false],
        );
    }

    private function upload(string $type = 'agreement', string $name = 'paper.pdf'): array
    {
        return ['documents' => [['type' => $type, 'file' => UploadedFile::fake()->create($name, 20, 'application/pdf')]]];
    }

    private function building(): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => 'DOC-B', 'name' => 'Document building',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    public function test_vehicle_and_machine_create_pages_offer_master_document_types(): void
    {
        foreach (['vehicle', 'machine'] as $kind) {
            $this->actingAs($this->owner)->get(route('core.properties.create', ['kind' => $kind]))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('Core/Properties/Form')
                    ->where('kind', $kind)
                    ->where('options.document_types', fn ($types) => collect($types)->pluck('code')->contains('deed')));
        }
    }

    public function test_vehicle_and_machine_save_documents_with_types(): void
    {
        foreach (['vehicle', 'machine'] as $kind) {
            $this->actingAs($this->owner)->post(route('core.properties.store'), $this->upload('insurance', "$kind.pdf") + [
                'kind' => $kind,
                'code' => strtoupper($kind).'-DOC',
                'name' => ucfirst($kind).' document',
                'ownership_type' => 'own',
                'lifecycle_status' => 'operational',
                'is_active' => true,
            ])->assertSessionHasNoErrors()->assertRedirect();

            $property = Property::query()->where('code', strtoupper($kind).'-DOC')->firstOrFail();
            $this->assertSame($kind, $property->kind);
            $doc = PropertyDocument::query()->where('property_id', $property->id)->firstOrFail();
            $this->assertSame('insurance', $doc->document_type);
            Storage::disk('local')->assertExists($doc->path);

            $this->actingAs($this->owner)->get(route('core.properties.show', $property))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('property.documents', 1));
        }
    }

    public function test_building_create_page_and_saved_documents(): void
    {
        $this->actingAs($this->owner)->get(route('rental.buildings.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rental/Buildings/Form')->has('documentTypes'));

        $this->actingAs($this->owner)->post(route('rental.buildings.store'), $this->upload('drawing', 'plan.pdf') + [
            'code' => 'DOC-NEW', 'name' => 'New building', 'type' => 'residential', 'floors_count' => 1,
            'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'is_active' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $building = Building::query()->where('code', 'DOC-NEW')->firstOrFail();
        $this->assertNotNull($building->property_id);
        $doc = PropertyDocument::query()->where('property_id', $building->property_id)->firstOrFail();
        $this->assertSame('drawing', $doc->document_type);

        $this->actingAs($this->owner)->get(route('rental.buildings.show', $building))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('documents', 1)
                ->where('documents.0.url', route('attachments.file', ['owner' => 'building', 'id' => $building->id, 'document' => $doc->id])));

        $this->actingAs($this->owner)
            ->get(route('attachments.file', ['owner' => 'building', 'id' => $building->id, 'document' => $doc->id]))
            ->assertOk();

        $this->actingAs($this->owner)->post(route('attachments.store', ['owner' => 'building', 'id' => $building->id]), $this->upload('noc', 'noc.pdf'))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, PropertyDocument::query()->where('property_id', $building->property_id)->count());
    }

    public function test_building_list_offers_preview_and_download_of_documents(): void
    {
        $building = $this->building();
        $empty = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'DOC-E', 'name' => 'Empty building',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $this->actingAs($this->owner)->post(route('attachments.store', ['owner' => 'building', 'id' => $building->id]), [
            'documents' => [
                ['type' => 'drawing', 'file' => UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.4\nfirst")],
                ['type' => 'noc', 'file' => UploadedFile::fake()->createWithContent('noc.pdf', "%PDF-1.4\nsecond")],
            ],
        ])->assertSessionHasNoErrors();

        $rows = collect($this->actingAs($this->owner)->get(route('rental.buildings.index'))->assertOk()->inertiaProps()['buildings']);
        $row = $rows->firstWhere('id', $building->id);
        $this->assertSame(['plan.pdf', 'noc.pdf'], array_column($row['documents'], 'name'));
        $this->assertTrue($row['documents'][0]['pdf']);
        $this->assertSame([], $rows->firstWhere('id', $empty->id)['documents']);
        $this->assertNull($rows->firstWhere('id', $empty->id)['documents_zip_url']);

        $preview = $this->actingAs($this->owner)->get($row['documents'][0]['url'])->assertOk();
        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        $this->actingAs($this->owner)->get($row['documents'][0]['download_url'])->assertOk()->assertDownload('plan.pdf');

        $all = $this->actingAs($this->owner)->get($row['documents_zip_url'])->assertOk()->assertDownload('DOC-B-documents.zip');
        $bytes = file_get_contents($all->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('first', $bytes);
        $this->assertStringContainsString('second', $bytes);
        $this->actingAs($this->owner)->get(route('attachments.download', ['owner' => 'building', 'id' => $empty->id]))->assertNotFound();

        $viewer = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $viewer->givePermissionTo('rental.buildings.view');
        $this->actingAs($viewer->fresh())->get($row['documents_zip_url'])->assertNotFound();

        $viewer->buildings()->attach($building->id);
        $this->actingAs($viewer->fresh())->get($row['documents_zip_url'])->assertOk();

        $viewer->permissionOverrides()->create(['permission' => 'rental.buildings.document_download', 'effect' => UserPermissionOverride::DENY]);
        $this->actingAs($viewer->fresh())->get($row['documents_zip_url'])->assertForbidden();
        $this->actingAs($viewer->fresh())->get($row['documents'][0]['download_url'])->assertForbidden();
    }

    public function test_unit_documents_can_be_saved_and_downloaded(): void
    {
        $building = $this->building();
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 0, 'name' => 'Ground']);

        $this->actingAs($this->owner)->get(route('rental.units.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rental/Units/Form')->has('documentTypes'));

        $this->actingAs($this->owner)->post(route('rental.units.store'), $this->upload('agreement', 'unit.pdf') + [
            'building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => 'U-DOC', 'type' => 'flat',
            'base_rent' => 15000, 'service_charge' => 1000, 'furnishing' => 'unfurnished', 'status' => 'vacant',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $unit = Unit::query()->where('unit_no', 'U-DOC')->firstOrFail();
        $doc = PropertyDocument::query()->where('unit_id', $unit->id)->firstOrFail();
        $this->assertNull($doc->property_id);
        $this->assertSame('agreement', $doc->document_type);

        $this->actingAs($this->owner)->get(route('rental.units.show', $unit))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('documents', 1)->has('documentTypes'));

        $this->actingAs($this->owner)
            ->get(route('attachments.file', ['owner' => 'unit', 'id' => $unit->id, 'document' => $doc->id]))
            ->assertOk();

        $this->actingAs($this->owner)->post(route('attachments.store', ['owner' => 'unit', 'id' => $unit->id]), $this->upload('utility', 'bill.pdf'))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, PropertyDocument::query()->where('unit_id', $unit->id)->count());
    }

    public function test_tenant_documents_can_be_saved_and_downloaded(): void
    {
        $this->actingAs($this->owner)->get(route('rental.tenants.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rental/Tenants/Form')->has('documentTypes'));

        $this->actingAs($this->owner)->post(route('rental.tenants.store'), $this->upload('tenant_agreement', 'tenant.pdf') + [
            'name' => 'Document Tenant', 'phone' => '01710000001', 'type' => 'family', 'police_verification_status' => 'pending', 'blacklisted' => false,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $tenant = Tenant::query()->where('phone', '01710000001')->firstOrFail();
        $doc = PropertyDocument::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertNull($doc->property_id);
        $this->assertSame('tenant_agreement', $doc->document_type);

        $this->actingAs($this->owner)->get(route('rental.tenants.show', $tenant))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('documents', 1)->has('documentTypes'));

        $this->actingAs($this->owner)
            ->get(route('attachments.file', ['owner' => 'tenant', 'id' => $tenant->id, 'document' => $doc->id]))
            ->assertOk();

        $this->actingAs($this->owner)->post(route('attachments.store', ['owner' => 'tenant', 'id' => $tenant->id]), $this->upload('other', 'extra.pdf'))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, PropertyDocument::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, DB::table('rental_tenant_documents')->where('tenant_id', $tenant->id)->count());
    }

    public function test_unit_document_cannot_be_downloaded_through_another_unit(): void
    {
        $building = $this->building();
        $floor = Floor::create(['building_id' => $building->id, 'level_no' => 0, 'name' => 'Ground']);
        $first = Unit::create(['building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => 'A1', 'type' => 'flat']);
        $second = Unit::create(['building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => 'A2', 'type' => 'flat']);

        $this->actingAs($this->owner)->post(route('attachments.store', ['owner' => 'unit', 'id' => $first->id]), $this->upload())
            ->assertSessionHasNoErrors();
        $doc = PropertyDocument::query()->where('unit_id', $first->id)->firstOrFail();

        $this->actingAs($this->owner)
            ->get(route('attachments.file', ['owner' => 'unit', 'id' => $second->id, 'document' => $doc->id]))
            ->assertNotFound();
    }

    public function test_document_type_must_come_from_master_data(): void
    {
        $this->actingAs($this->owner)->post(route('rental.tenants.store'), $this->upload('not-a-type') + [
            'name' => 'Bad Type', 'phone' => '01710000002', 'type' => 'family', 'police_verification_status' => 'pending', 'blacklisted' => false,
        ])->assertSessionHasErrors('documents.0.type');

        $this->assertDatabaseMissing('rental_tenants', ['phone' => '01710000002']);
    }
}

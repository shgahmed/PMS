<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Models\UserPermissionOverride;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\TenantDocument;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\TenantDocumentService;
use Tests\TestCase;

class UnitTenantListTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    private Floor $floor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        Storage::fake('local');
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'LST', 'name' => 'List tower',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $this->floor = Floor::create(['building_id' => $this->building->id, 'level_no' => 0, 'name' => 'Ground']);
    }

    private function unit(array $extra = []): array
    {
        return $extra + [
            'building_id' => $this->building->id, 'floor_id' => $this->floor->id, 'unit_no' => 'A1', 'type' => 'flat',
            'base_rent' => 15000, 'service_charge' => 1000, 'furnishing' => 'unfurnished', 'status' => 'vacant',
        ];
    }

    private function tenant(array $extra = []): array
    {
        return $extra + ['name' => 'Rahim', 'phone' => '01710000001', 'type' => 'family', 'police_verification_status' => 'pending', 'blacklisted' => false];
    }

    private function pdf(string $name, string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n{$body}");
    }

    private function props(string $url, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->owner)->get($url)->assertOk()->inertiaProps();
    }

    private function zip(string $url): string
    {
        $response = $this->actingAs($this->owner)->get($url)->assertOk();

        return file_get_contents($response->baseResponse->getFile()->getPathname());
    }

    private function deny(User $user, string $permission): User
    {
        $user->permissionOverrides()->create(['permission' => $permission, 'effect' => UserPermissionOverride::DENY]);

        return $user->fresh();
    }

    public function test_unit_list_offers_preview_and_download_of_documents(): void
    {
        $this->actingAs($this->owner)->post('/rental/units', $this->unit(['documents' => [
            ['type' => 'agreement', 'file' => $this->pdf('one.pdf', 'first-body')],
            ['type' => 'utility', 'file' => $this->pdf('two.pdf', 'second-body')],
        ]]))->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post('/rental/units', $this->unit(['unit_no' => 'A2']))->assertSessionHasNoErrors();

        [$row, $empty] = $this->props('/rental/units')['units']['data'];
        $this->assertSame(['one.pdf', 'two.pdf'], array_column($row['documents'], 'name'));
        $this->assertSame([], $empty['documents']);
        $this->assertNull($empty['documents_zip_url']);

        $preview = $this->actingAs($this->owner)->get($row['documents'][0]['url'])->assertOk();
        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        $this->actingAs($this->owner)->get($row['documents'][0]['download_url'])->assertDownload('one.pdf');
        $this->assertStringContainsString('second-body', $this->zip($row['documents_zip_url']));

        $viewer = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $viewer->givePermissionTo('rental.units.view');
        $this->actingAs($viewer->fresh())->get($row['documents_zip_url'])->assertNotFound();
        $viewer->buildings()->attach($this->building->id);
        $this->actingAs($viewer->fresh())->get($row['documents_zip_url'])->assertOk();
        $this->actingAs($this->deny($viewer, 'rental.units.document_download'))->get($row['documents_zip_url'])->assertForbidden();
    }

    public function test_tenant_list_combines_attached_and_checked_papers(): void
    {
        $this->actingAs($this->owner)->post('/rental/tenants', $this->tenant(['documents' => [
            ['type' => 'tenant_agreement', 'file' => $this->pdf('deal.pdf', 'attached-body')],
        ]]))->assertSessionHasNoErrors();
        $tenant = Tenant::query()->firstOrFail();
        $service = app(TenantDocumentService::class);
        $service->store($tenant, $this->pdf('nid.pdf', 'paper-body'), 'nid', null);
        $refused = $service->store($tenant, $this->pdf('bad.pdf', 'refused-body'), 'photo', null);
        $service->reject($refused, $this->owner, 'Blurry');

        $row = $this->props('/rental/tenants')['tenants']['data'][0];
        $this->assertSame(['deal.pdf', 'nid.pdf'], array_column($row['documents'], 'name'));
        $this->assertSame('enums.doc_type.nid', $row['documents'][1]['label_key']);
        $this->assertSame(1, $row['pending_docs']);

        $preview = $this->actingAs($this->owner)->get($row['documents'][1]['url'])->assertOk();
        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        $this->actingAs($this->owner)->get($row['documents'][1]['download_url'])->assertDownload('nid.pdf');

        $bytes = $this->zip($row['documents_zip_url']);
        $this->assertStringContainsString('attached-body', $bytes);
        $this->assertStringContainsString('paper-body', $bytes);
        $this->assertStringNotContainsString('refused-body', $bytes);

        $viewer = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $viewer = $this->deny($viewer, 'rental.tenants.kyc_download');
        $this->assertSame(['deal.pdf'], array_column($this->props('/rental/tenants', $viewer)['tenants']['data'][0]['documents'], 'name'));
        $limited = $this->actingAs($viewer)->get($row['documents_zip_url'])->assertOk();
        $this->assertStringNotContainsString('paper-body', file_get_contents($limited->baseResponse->getFile()->getPathname()));

        $this->actingAs($this->deny($viewer, 'rental.tenants.document_download'))->get($row['documents_zip_url'])->assertForbidden();
        $this->assertSame(2, TenantDocument::query()->count());
    }

    public function test_add_forms_list_saved_records_and_come_back_after_changes(): void
    {
        $back = ['return_to' => 'create'];

        $this->actingAs($this->owner)->post('/rental/units', $this->unit($back))->assertRedirect('/rental/units/create');
        $unit = Unit::query()->firstOrFail();
        $saved = $this->props('/rental/units/create')['saved'];
        $this->assertSame(['A1', 'List tower', 'Ground'], [$saved[0]['unit_no'], $saved[0]['building'], $saved[0]['floor']]);
        $this->assertSame('create', $this->props("/rental/units/{$unit->id}/edit?return_to=create")['returnTo']);
        $this->assertNull($this->props("/rental/units/{$unit->id}/edit")['returnTo']);
        $this->actingAs($this->owner)->put("/rental/units/{$unit->id}", $this->unit($back + ['unit_no' => 'B1']))->assertRedirect('/rental/units/create');
        $this->actingAs($this->owner)->delete("/rental/units/{$unit->id}", $back)->assertRedirect('/rental/units/create');
        $this->assertSame([], $this->props('/rental/units/create')['saved']);

        $this->actingAs($this->owner)->post('/rental/tenants', $this->tenant($back))->assertRedirect('/rental/tenants/create');
        $tenant = Tenant::query()->firstOrFail();
        $this->assertSame('Rahim', $this->props('/rental/tenants/create')['saved'][0]['name']);
        $this->assertSame('create', $this->props("/rental/tenants/{$tenant->id}/edit?return_to=create")['returnTo']);
        $this->actingAs($this->owner)->put("/rental/tenants/{$tenant->id}", $this->tenant($back + ['name' => 'Karim']))->assertRedirect('/rental/tenants/create');
        $this->actingAs($this->owner)->delete("/rental/tenants/{$tenant->id}", $back)->assertRedirect('/rental/tenants/create');
        $this->assertSame([], $this->props('/rental/tenants/create')['saved']);
    }
}

<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Property;
use Modules\Core\Models\PropertyDocument;
use Tests\TestCase;

class PropertyDocumentUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        Storage::fake('local');
    }

    private function land(array $extra = []): array
    {
        return $extra + [
            'kind' => 'land',
            'code' => 'LAND-DOC',
            'name' => 'Document land',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
            'is_active' => true,
        ];
    }

    public function test_land_create_page_offers_document_types(): void
    {
        $this->actingAs($this->owner)->get(route('core.properties.create', ['kind' => 'land']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Core/Properties/Form')
                ->where('kind', 'land')
                ->has('options.document_types')
                ->where('options.document_types', fn ($types) => collect($types)->pluck('code')->contains('deed')));
    }

    public function test_land_can_be_saved_with_documents_and_their_types(): void
    {
        $this->actingAs($this->owner)->post(route('core.properties.store'), $this->land([
            'documents' => [
                ['type' => 'deed', 'file' => UploadedFile::fake()->create('deed.pdf', 20, 'application/pdf')],
                ['type' => 'tax_receipt', 'file' => UploadedFile::fake()->create('tax.jpg', 10, 'image/jpeg')],
                ['type' => '', 'file' => null],
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $property = Property::query()->where('code', 'LAND-DOC')->firstOrFail();
        $docs = PropertyDocument::query()->where('property_id', $property->id)->orderBy('id')->get();

        $this->assertCount(2, $docs);
        $this->assertSame('deed', $docs[0]->document_type);
        $this->assertSame('deed.pdf', $docs[0]->original_name);
        $this->assertSame('tax_receipt', $docs[1]->document_type);
        Storage::disk('local')->assertExists($docs[0]->path);
        Storage::disk('local')->assertExists($docs[1]->path);

        $this->actingAs($this->owner)->get(route('core.properties.show', $property))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('property.documents', 2)
                ->where('property.documents.0.document_type', 'deed'));

        $this->actingAs($this->owner)
            ->get(route('core.properties.documents.file', [$property->id, $docs[0]->id]))
            ->assertOk();
    }

    public function test_uploaded_document_requires_a_document_type(): void
    {
        $this->actingAs($this->owner)->post(route('core.properties.store'), $this->land([
            'documents' => [
                ['type' => '', 'file' => UploadedFile::fake()->create('scan.pdf', 20, 'application/pdf')],
            ],
        ]))->assertSessionHasErrors('documents.0.type');

        $this->assertDatabaseMissing('core_properties', ['code' => 'LAND-DOC']);
    }

    public function test_document_file_must_belong_to_the_property(): void
    {
        $this->actingAs($this->owner)->post(route('core.properties.store'), $this->land([
            'documents' => [
                ['type' => 'deed', 'file' => UploadedFile::fake()->create('deed.pdf', 20, 'application/pdf')],
            ],
        ]))->assertRedirect();

        $property = Property::query()->where('code', 'LAND-DOC')->firstOrFail();
        $doc = PropertyDocument::query()->firstOrFail();

        $other = Property::create([
            'org_id' => $property->org_id,
            'code' => 'LAND-OTHER',
            'name' => 'Other land',
            'kind' => 'land',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
            'is_active' => true,
            'total_investment_cost' => 0,
        ]);

        $this->actingAs($this->owner)
            ->get(route('core.properties.documents.file', [$other->id, $doc->id]))
            ->assertNotFound();
    }
}

<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class BuildingSavedListTest extends TestCase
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

    private function data(array $extra = []): array
    {
        return $extra + [
            'code' => 'B-1', 'name' => 'List tower', 'area' => 'Banani', 'type' => 'residential',
            'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'is_active' => true, 'return_to' => 'create',
        ];
    }

    private function saved(?User $as = null): array
    {
        return $this->actingAs($as ?? $this->owner)->get('/rental/buildings/create')->assertOk()->inertiaProps('saved');
    }

    public function test_add_form_lists_saved_buildings_and_comes_back_after_changes(): void
    {
        $this->actingAs($this->owner)->post('/rental/buildings', $this->data([
            'floors_count' => 3,
            'documents' => [['type' => 'agreement', 'file' => UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.4\nplan")]],
        ]))->assertRedirect('/rental/buildings/create');
        $building = Building::query()->where('code', 'B-1')->firstOrFail();

        $row = collect($this->saved())->firstWhere('id', $building->id);
        $this->assertSame(['List tower', 'Banani', 3, 0], [$row['name'], $row['area'], $row['floors_count'], $row['units_total']]);
        $this->assertSame('plan.pdf', $row['documents'][0]['original_name']);
        $this->get($row['documents'][0]['url'])->assertOk();

        $this->put("/rental/buildings/{$building->id}", $this->data(['name' => 'Renamed tower', 'floors_count' => '']))
            ->assertRedirect('/rental/buildings/create');
        $row = collect($this->saved())->firstWhere('id', $building->id);
        $this->assertSame(['Renamed tower', 3], [$row['name'], $row['floors_count']]);

        $this->delete("/rental/buildings/{$building->id}", ['return_to' => 'create'])->assertRedirect('/rental/buildings/create');
        $this->assertNull(collect($this->saved())->firstWhere('id', $building->id));
    }

    public function test_building_with_units_stays_and_restricted_users_see_only_theirs(): void
    {
        $this->actingAs($this->owner)->post('/rental/buildings', $this->data(['floors_count' => 1]));
        $building = Building::query()->where('code', 'B-1')->firstOrFail();
        $floor = Floor::query()->where('building_id', $building->id)->firstOrFail();
        Unit::create(['building_id' => $building->id, 'floor_id' => $floor->id, 'unit_no' => 'A1']);

        $this->from('/rental/buildings/create')->delete("/rental/buildings/{$building->id}", ['return_to' => 'create'])
            ->assertRedirect('/rental/buildings/create')->assertSessionHas('error');
        $this->assertSame(1, collect($this->saved())->firstWhere('id', $building->id)['units_total']);

        $mine = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'MINE', 'name' => 'Mine',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $manager->givePermissionTo('rental.buildings.manage');
        $manager->buildings()->attach($mine->id);

        $this->assertSame(['MINE'], array_column($this->saved($manager->fresh()), 'code'));
    }
}

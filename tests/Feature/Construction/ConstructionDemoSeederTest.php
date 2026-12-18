<?php

namespace Tests\Feature\Construction;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Construction\Database\Seeders\ConstructionDemoSeeder;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\BoqVersion;
use Modules\Construction\Models\Labour;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Requisition;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

class ConstructionDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_creates_an_active_project_with_budget_and_waiting_requisition(): void
    {
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        $this->seed(ConstructionDemoSeeder::class);

        $project = Project::query()->where('name', ConstructionDemoSeeder::PROJECT_NAME)->firstOrFail();
        $this->assertSame('active', $project->status);
        $this->assertNotNull($project->budget);
        $this->assertSame('approved', $project->budget->status);
        $this->assertGreaterThan(0, BoqVersion::query()->where('project_id', $project->id)->count());
        $this->assertGreaterThan(0, BoqItem::query()->whereIn('version_id', BoqVersion::query()->where('project_id', $project->id)->select('id'))->count());

        $this->assertGreaterThan(0, Labour::query()->where('project_id', $project->id)->count());
        $this->assertSame(1, Requisition::query()->where('project_id', $project->id)->where('status', 'submitted')->count());

        $this->seed(ConstructionDemoSeeder::class);
        $this->assertSame(1, Project::query()->where('name', ConstructionDemoSeeder::PROJECT_NAME)->count());
    }
}

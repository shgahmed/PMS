<?php

namespace Modules\Construction\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Construction\Models\Project;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;

/** @extends Factory<Project> */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

    public function definition(): array
    {
        $code = 'PRJ-'.fake()->unique()->numerify('####');
        $name = fake()->words(2, true).' Tower';

        $building = Building::create([
            'org_id' => Organization::current()->id,
            'code' => $code,
            'name' => $name,
            'type' => 'residential',
            'lifecycle_status' => 'under_construction',
            'is_active' => true,
        ]);

        return [
            'code' => $code,
            'building_id' => $building->id,
            'name' => $name,
            'status' => 'active',
            'land_unit' => 'katha',
            'floors_planned' => 5,
            'basements' => 1,
            'units_planned' => 10,
            'budget_total' => 0,
            'progress' => 0,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Project $project) {
            $project->building?->forceFill(['project_id' => $project->id])->save();
        });
    }

    public function planning(): static
    {
        return $this->state(fn () => ['status' => 'planning']);
    }

    public function completed(): static
    {
        return $this->state(fn () => ['status' => 'completed', 'progress' => 100]);
    }

    public function handedOver(): static
    {
        return $this->state(fn () => ['status' => 'handed_over', 'progress' => 100]);
    }
}

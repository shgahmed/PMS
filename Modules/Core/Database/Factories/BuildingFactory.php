<?php

namespace Modules\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;

/** @extends Factory<Building> */
class BuildingFactory extends Factory
{
    protected $model = Building::class;

    public function definition(): array
    {
        $code = 'B-'.fake()->unique()->numerify('####');

        return [
            'org_id' => Organization::current()->id,
            'code' => $code,
            'name' => fake()->streetName().' Residence',
            'type' => 'residential',
            'ownership_type' => 'own',
            'lifecycle_status' => 'operational',
            'is_active' => true,
        ];
    }

    public function underConstruction(): static
    {
        return $this->state(fn () => ['lifecycle_status' => 'under_construction']);
    }
}

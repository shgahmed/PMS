<?php

namespace Modules\Construction\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Construction\Models\Equipment;
use Modules\Construction\Models\Project;

/** @extends Factory<Equipment> */
class EquipmentFactory extends Factory
{
    protected $model = Equipment::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => fake()->randomElement(['Mixer', 'Crane', 'Pump']).'-'.fake()->numberBetween(1, 99),
            'type' => fake()->randomElement(Equipment::TYPES),
            'ownership' => 'owned',
            'rent_rate' => null,
            'rent_basis' => null,
            'status' => 'active',
            'in_date' => today()->toDateString(),
        ];
    }

    public function rented(float $rate = 1000, string $basis = 'hour'): static
    {
        return $this->state(fn () => [
            'ownership' => 'rented',
            'rent_rate' => $rate,
            'rent_basis' => $basis,
        ]);
    }
}

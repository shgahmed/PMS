<?php

namespace Modules\Construction\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Construction\Models\Equipment;
use Modules\Construction\Models\EquipmentUsage;

/** @extends Factory<EquipmentUsage> */
class EquipmentUsageFactory extends Factory
{
    protected $model = EquipmentUsage::class;

    public function definition(): array
    {
        return [
            'equipment_id' => Equipment::factory(),
            'date' => today()->toDateString(),
            'hours' => 8,
            'fuel_litre' => 0,
            'operator' => fake()->firstName(),
        ];
    }
}

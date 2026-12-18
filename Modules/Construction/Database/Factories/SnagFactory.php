<?php

namespace Modules\Construction\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Snag;

/** @extends Factory<Snag> */
class SnagFactory extends Factory
{
    protected $model = Snag::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'unit_label' => fake()->bothify('?#?'),
            'area' => fake()->randomElement(['bath', 'kitchen', 'lobby', 'balcony']),
            'description' => fake()->sentence(4),
            'status' => 'open',
            'due_date' => today()->addDays(7)->toDateString(),
        ];
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => 'closed',
            'closed_at' => now(),
            'photo_after' => 'quality/snags/fake-after.jpg',
        ]);
    }

    public function fixed(): static
    {
        return $this->state(fn () => [
            'status' => 'fixed',
            'photo_after' => 'quality/snags/fake-after.jpg',
        ]);
    }
}

<?php

namespace Modules\Construction\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Construction\Models\Ncr;
use Modules\Construction\Models\Project;

/** @extends Factory<Ncr> */
class NcrFactory extends Factory
{
    protected $model = Ncr::class;

    public function definition(): array
    {
        return [
            'ncr_no' => 'NCR-'.now()->format('Y').'-'.fake()->unique()->numerify('####'),
            'project_id' => Project::factory(),
            'source_type' => 'manual',
            'description' => fake()->sentence(6),
            'severity' => 'major',
            'status' => 'open',
        ];
    }

    public function closed(): static
    {
        return $this->state(fn () => ['status' => 'closed', 'closed_at' => now()]);
    }

    public function critical(): static
    {
        return $this->state(fn () => ['severity' => 'critical']);
    }
}

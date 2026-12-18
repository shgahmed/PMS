<?php

namespace Modules\Construction\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Construction\Models\Inspection;
use Modules\Construction\Models\Project;

/** @extends Factory<Inspection> */
class InspectionFactory extends Factory
{
    protected $model = Inspection::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'type' => 'rebar',
            'floor_label' => (string) fake()->numberBetween(1, 10),
            'checklist' => null,
            'result' => 'pending',
            'date' => today()->toDateString(),
            'photos' => [],
            'remark' => null,
        ];
    }

    public function prePour(): static
    {
        return $this->state(fn () => [
            'type' => 'pre_pour',
            'checklist' => collect(Inspection::PRE_POUR_ITEMS)
                ->map(fn ($k) => ['key' => $k, 'ok' => null, 'note' => null])
                ->values()->all(),
        ]);
    }

    public function passed(): static
    {
        return $this->state(fn () => ['result' => 'pass']);
    }

    public function cancelled(): static
    {
        return $this->state(fn () => ['result' => 'cancelled']);
    }
}

<?php

namespace Modules\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;

/** @extends Factory<Expense> */
class ExpenseFactory extends Factory
{
    protected $model = Expense::class;

    public function definition(): array
    {
        $category = ExpenseCategory::query()->first()
            ?? ExpenseCategory::create(['name' => 'General', 'module' => 'rental', 'type' => 'operating']);

        return [
            'voucher_no' => 'EX-'.fake()->unique()->numerify('######'),
            'building_id' => null,
            'category_id' => $category->id,
            'date' => today()->toDateString(),
            'description' => fake()->sentence(3),
            'amount' => fake()->randomFloat(2, 100, 5000),
            'payment_method' => 'cash',
            'status' => 'approved',
            'module' => 'rental',
        ];
    }

    public function pending(): static
    {
        return $this->state(fn () => ['status' => 'pending']);
    }
}

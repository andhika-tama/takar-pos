<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Every product gets its base unit (pcs, factor 1), so baseUnit() always works.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'category_id' => Category::factory(),
            'cost_price' => fake()->numberBetween(1, 50) * 100,
            'low_stock_threshold' => 5,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Product $product) {
            ProductUnit::factory()->for($product)->create(['name' => 'pcs', 'factor' => 1]);
        });
    }
}

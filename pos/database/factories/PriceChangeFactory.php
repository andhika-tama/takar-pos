<?php

namespace Database\Factories;

use App\Models\PriceChange;
use App\Models\ProductUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PriceChange>
 */
class PriceChangeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'product_unit_id' => ProductUnit::factory(),
            'sell_price' => fake()->numberBetween(1, 100) * 500,
            'tiers' => [],
            'effective_at' => now(),
        ];
    }
}

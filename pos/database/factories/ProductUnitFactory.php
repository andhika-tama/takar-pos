<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A larger unit of a product; the product's base unit comes from ProductFactory.
 *
 * @extends Factory<ProductUnit>
 */
class ProductUnitFactory extends Factory
{
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'name' => 'dus',
            'factor' => fake()->numberBetween(2, 100),
            'sell_price' => fake()->numberBetween(1, 100) * 500,
            'barcode' => null,
        ];
    }
}

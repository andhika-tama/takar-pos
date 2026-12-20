<?php

namespace Database\Factories;

use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'lead_time_days' => fake()->numberBetween(1, 14),
            'min_order_qty' => 1,
            'whatsapp' => null,
        ];
    }
}

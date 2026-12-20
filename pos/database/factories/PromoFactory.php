<?php

namespace Database\Factories;

use App\Models\Promo;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A 10% promo running from an hour ago until tomorrow, covering nothing until products or categories are attached.
 *
 * @extends Factory<Promo>
 */
class PromoFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Promo '.fake()->unique()->numberBetween(1, 999999),
            'discount_type' => 'percent',
            'discount_value' => 1000,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDay(),
            'created_by' => User::factory()->owner(),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\ShopSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The single settings row; prefer ShopSetting::current() unless a test needs other values.
 *
 * @extends Factory<ShopSetting>
 */
class ShopSettingFactory extends Factory
{
    public function definition(): array
    {
        return ['id' => 1, 'business_name' => 'Warung Bu Sari'];
    }
}

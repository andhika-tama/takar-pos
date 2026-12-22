<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\User;

/** D20: what a new shop still has to do before it sells. */
final class Setup
{
    /**
     * The five steps in order, or null once the shop has ever sold (a voided or returned sale counts).
     *
     * @return array<string, array{done: bool, count: int}>|null
     */
    public static function steps(): ?array
    {
        if (Sale::exists()) {
            return null;
        }

        $step = fn (int $count) => ['done' => $count > 0, 'count' => $count];

        return [
            // The migration names a new shop after the app.
            'shop' => $step((int) (ShopSetting::current()->business_name !== config('app.name'))),
            'category' => $step(Category::count()),
            'product' => $step(Product::whereNull('deactivated_at')->count()),
            'kasir' => $step(User::where('role', Role::Kasir)->where('active', true)->count()),
            'sale' => $step(0),
        ];
    }
}

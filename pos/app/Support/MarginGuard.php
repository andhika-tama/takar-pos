<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ShopSetting;

/** MRG-1: active units whose margin at the product's base cost is below the Owner's minimum. Integer math only; never changes a price. */
final class MarginGuard
{
    /** @return list<array{unit: string, margin_bp: int, suggested_price: int}> */
    public static function check(Product $product, ?int $minBp = null): array
    {
        $min = $minBp ?? ShopSetting::current()->min_margin_bp; // a list passes it in: one read, not one per row
        $flagged = [];

        foreach ($product->units->whereNull('deactivated_at')->sortBy('factor') as $unit) {
            $price = $unit->sell_price;
            $cost = $product->cost_price * $unit->factor;
            // An unpriced unit (Rp0) has no margin to judge.
            if ($price <= 0 || ($price - $cost) * 10000 >= $min * $price) {
                continue;
            }

            // At a minimum of 100% no price can restore the margin, so the suggestion uses 99.99%.
            $keep = 10000 - min($min, 9999);
            $flagged[] = [
                'unit' => $unit->name,
                'margin_bp' => self::marginBp($price, $cost),
                'suggested_price' => intdiv($cost * 10000 + $keep * 100 - 1, $keep * 100) * 100,
            ];
        }

        return $flagged;
    }

    /** The margin on a sell price above zero, in basis points. */
    public static function marginBp(int $price, int $cost): int
    {
        return intdiv(($price - $cost) * 10000, $price);
    }

    /** Basis points shown as a percent with one decimal, without floats. */
    public static function percent(int $bp): string
    {
        return ($bp < 0 ? '-' : '').intdiv(abs($bp), 100).','.intdiv(abs($bp) % 100, 10).'%';
    }
}

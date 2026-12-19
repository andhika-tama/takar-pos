<?php

namespace App\Support;

use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use Carbon\CarbonInterface;

/** OFF-9: what a unit cost, and whether it was sellable, at a past instant (checks offline sales at sync). */
class PriceHistory
{
    /** The latest price row with effective_at <= $t; a change at exactly $t counts. Null before the first row. */
    public static function at(int $productUnitId, CarbonInterface $t): ?PriceChange
    {
        return PriceChange::where('product_unit_id', $productUnitId)
            ->where('effective_at', '<=', $t->format('Y-m-d H:i:s.uP')) // a bound Carbon loses microseconds
            ->orderByDesc('effective_at')->orderByDesc('id')
            ->first();
    }

    public static function wasActiveAt(int $productId, CarbonInterface $t): bool
    {
        return self::activeAt(Product::class, $productId, $t);
    }

    public static function unitWasActiveAt(int $productUnitId, CarbonInterface $t): bool
    {
        return self::activeAt(ProductUnit::class, $productUnitId, $t);
    }

    /** @param class-string<Product|ProductUnit> $model */
    private static function activeAt(string $model, int $id, CarbonInterface $t): bool
    {
        return $model::whereKey($id)
            ->where(fn ($q) => $q->whereNull('deactivated_at')->orWhere('deactivated_at', '>', $t->format('Y-m-d H:i:s.uP')))
            ->exists();
    }
}

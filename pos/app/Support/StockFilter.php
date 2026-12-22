<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/** D3: the active products that are running low or are out. Stock and threshold are in base units. */
final class StockFilter
{
    /** Above zero, at or below the product's threshold. */
    public static function low(): Builder
    {
        return self::active()->where('stock_on_hand', '>', 0)->whereColumn('stock_on_hand', '<=', 'low_stock_threshold');
    }

    public static function out(): Builder
    {
        return self::active()->where('stock_on_hand', '<=', 0);
    }

    public static function lowOrOut(): Builder
    {
        return self::active()->where(fn (Builder $q) => $q->where('stock_on_hand', '<=', 0)->orWhereColumn('stock_on_hand', '<=', 'low_stock_threshold'));
    }

    private static function active(): Builder
    {
        return Product::query()->whereNull('deactivated_at');
    }
}

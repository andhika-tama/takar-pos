<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** MRG-2: active products with stock and no sale in the last $days days, biggest stock value at cost first. */
final class SlowMovers
{
    /** @return Collection<int, Product> */
    public static function list(int $days = 30): Collection
    {
        return self::query($days)->orderByRaw('stock_on_hand * cost_price DESC')->orderBy('name')->get();
    }

    /** Unordered, so it can also be counted. */
    public static function query(int $days = 30): Builder
    {
        return Product::whereNull('deactivated_at')
            ->where('stock_on_hand', '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->whereColumn('sale_items.product_id', 'products.id')
                ->where('sales.sold_at', '>=', now()->subDays($days)));
    }
}

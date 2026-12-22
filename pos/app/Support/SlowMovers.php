<?php

namespace App\Support;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** MRG-2: active products with stock and no sale in the last $days days, biggest stock value at cost first. */
final class SlowMovers
{
    /** @return Collection<int, Product> */
    public static function list(int $days = 30): Collection
    {
        return self::query($days)->orderByRaw('stock_on_hand * cost_price DESC')->orderBy('name')->get();
    }

    /**
     * D17: each product's last sale and base units sold in the last 8 weeks, net of voids and returns. A line voided or
     * returned in full is not a sale; a product never sold is absent.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{last: CarbonImmutable, sold: int}>
     */
    public static function history(array $productIds): array
    {
        $corrected = DB::table('sale_correction_items')->selectRaw('sale_item_id, SUM(base_quantity) AS base')->groupBy('sale_item_id');

        return DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->leftJoinSub($corrected, 'r', 'r.sale_item_id', '=', 'i.id')
            ->whereIn('i.product_id', $productIds)
            ->whereRaw('i.base_quantity > COALESCE(r.base, 0)')
            ->groupBy('i.product_id')
            ->selectRaw('i.product_id, MAX(s.sold_at) AS last, COALESCE(SUM(i.base_quantity - COALESCE(r.base, 0)) FILTER (WHERE s.sold_at >= ?), 0) AS sold', [now()->subWeeks(8)->toIso8601String()])
            ->get()->mapWithKeys(fn ($row) => [$row->product_id => ['last' => CarbonImmutable::parse($row->last), 'sold' => (int) $row->sold]])
            ->all();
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

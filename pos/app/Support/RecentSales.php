<?php

namespace App\Support;

use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** D10: how much of each product sells in a week. */
final class RecentSales
{
    private const WEEKS = 4;

    /**
     * Base units net of voids and returns over the last four full weeks (Monday start, shop zone), divided by four and
     * rounded half up. One query for the whole page; a product with no sales is absent.
     *
     * @param  list<int>  $productIds
     * @return array<int, int> product id => base units per week
     */
    public static function perWeek(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $end = CarbonImmutable::now(ShopSetting::current()->time_zone)->startOfWeek(CarbonImmutable::MONDAY);
        $corrected = DB::table('sale_correction_items')->selectRaw('sale_item_id, SUM(base_quantity) AS base')->groupBy('sale_item_id');

        return DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->leftJoinSub($corrected, 'r', 'r.sale_item_id', '=', 'i.id')
            ->whereIn('i.product_id', $productIds)
            ->where('s.sold_at', '>=', $end->subWeeks(self::WEEKS)->toIso8601String())
            ->where('s.sold_at', '<', $end->toIso8601String())
            ->groupBy('i.product_id')
            ->selectRaw('i.product_id, SUM(i.base_quantity - COALESCE(r.base, 0)) AS base')
            ->pluck('base', 'product_id')
            ->map(fn ($base) => intdiv((int) $base + intdiv(self::WEEKS, 2), self::WEEKS))
            ->filter()
            ->all();
    }
}

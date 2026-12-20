<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * RST-1: the forecast input. Units sold per complete Monday week in the shop zone, in base units, with voids and returns
 * netted against the ORIGINAL sale's week (the same rule as SalesReport).
 */
final class WeeklySales
{
    /** Two years: enough for the service's backtests and seasonality, and a bounded payload. */
    public const MAX_WEEKS = 104;

    /**
     * Dense and oldest first: from the week of the product's first sale (at most MAX_WEEKS back) to the last complete
     * week before $asOf. [] when it has no sales in that window.
     *
     * @return list<int>
     */
    public static function forProduct(Product $product, CarbonImmutable $asOf, ?string $timeZone = null): array
    {
        $zone = $timeZone ?? ShopSetting::current()->time_zone;
        $end = $asOf->setTimezone($zone)->startOfWeek(CarbonImmutable::MONDAY); // the current, incomplete week
        $earliest = $end->subWeeks(self::MAX_WEEKS);

        $corrected = DB::table('sale_correction_items')->selectRaw('sale_item_id, SUM(base_quantity) AS base')->groupBy('sale_item_id');
        $sold = DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->leftJoinSub($corrected, 'r', 'r.sale_item_id', '=', 'i.id')
            ->where('i.product_id', $product->id)
            ->where('s.sold_at', '<', $end->toIso8601String()) // with its offset, so the DB session zone cannot shift it
            ->selectRaw("date_trunc('week', s.sold_at AT TIME ZONE ?::text)::date::text AS week, SUM(i.base_quantity - COALESCE(r.base, 0)) AS quantity", [$zone])
            ->groupBy('week')
            ->havingRaw('SUM(i.base_quantity - COALESCE(r.base, 0)) > 0') // a fully voided week does not start the series
            ->orderBy('week')
            ->pluck('quantity', 'week');

        if ($sold->isEmpty()) {
            return [];
        }

        $series = [];
        // A product first sold more than MAX_WEEKS ago still gets a full window, its older weeks cut off.
        for ($week = max(CarbonImmutable::parse($sold->keys()->first(), $zone), $earliest); $week < $end; $week = $week->addWeek()) {
            $series[] = (int) ($sold[$week->toDateString()] ?? 0);
        }

        return $series;
    }
}

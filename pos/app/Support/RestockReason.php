<?php

namespace App\Support;

use App\Models\ForecastResult;

/**
 * RST-4, RST-5, UNIT-4: the plain Indonesian reason on a restock row, from the result's own snapshots (no queries).
 * A row with no order says whether none is needed ("belum perlu pesan") or none is possible ("belum bisa dihitung").
 */
final class RestockReason
{
    public static function for(ForecastResult $r): string
    {
        if ($r->status === 'missing_lead_time') {
            return __('The supplier lead time is missing, so no order quantity can be worked out. Fill in the lead time on the supplier.');
        }

        if ($r->suggested_quantity === null || $r->weekly_rate === null) {
            return __('No order quantity can be worked out because the data is not enough: no sales for this product or its category yet.');
        }

        $reason = __('Average sold :rate/week, supplier lead time :lead days, stock :stock → :action', [
            'rate' => self::perWeek($r->weekly_rate),
            'lead' => angka($r->lead_time_snapshot),
            'stock' => angka($r->on_hand_snapshot),
            'action' => $r->suggested_quantity > 0 ? __('order :quantity', ['quantity' => self::quantity($r)]) : __('no order needed yet'),
        ]);

        if ($r->status === 'insufficient_data') {
            $fallback = $r->method === 'CATEGORY'
                ? __('Using the category average because the data is not enough yet.')
                : __('Using the average of the weeks so far because the data is not enough yet.');
            $reason = $fallback.' '.$reason;
        }

        return $reason;
    }

    /** D20: the suggested base units in the purchase unit with the base count, "2 dus (48 pcs)"; "30 pcs" when they are the same unit. */
    public static function quantity(ForecastResult $r): string
    {
        $base = angka($r->suggested_quantity).' '.$r->base_unit_name;
        if ($r->pack_size_snapshot === 1) {
            return $base;
        }

        // The service rounds up to whole purchase units; ceil keeps a stray remainder from showing too little.
        return angka(intdiv($r->suggested_quantity + $r->pack_size_snapshot - 1, $r->pack_size_snapshot)).' '.$r->purchase_unit_name.' ('.$base.')';
    }

    /** A weekly figure: a whole number (half-up) from 1, otherwise one decimal with a comma ("0,4"). */
    public static function perWeek(float $units): string
    {
        return $units >= 1 ? angka((int) round($units)) : number_format($units, 1, ',', '.');
    }
}

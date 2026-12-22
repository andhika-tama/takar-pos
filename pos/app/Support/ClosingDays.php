<?php

namespace App\Support;

use App\Models\DayClosing;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** D5: which business days still wait for their count. Days are shop-zone dates. */
final class ClosingDays
{
    /** Yesterday, when it had a sale that was not voided and has no standing closing; else null. */
    public static function unclosedYesterday(): ?CarbonImmutable
    {
        $today = CarbonImmutable::now(ShopSetting::current()->time_zone)->startOfDay();
        $yesterday = $today->subDay();
        if (DayClosing::whereDate('business_date', $yesterday->toDateString())->whereNull('reopened_at')->exists()) {
            return null;
        }

        $sold = DB::table('sales as s')
            ->where('s.sold_at', '>=', $yesterday->toIso8601String())->where('s.sold_at', '<', $today->toIso8601String())
            ->whereNotExists(fn ($q) => $q->from('sale_corrections as c')->whereColumn('c.sale_id', 's.id')->where('c.type', 'void'))
            ->exists();

        return $sold ? $yesterday : null;
    }
}

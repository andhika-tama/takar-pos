<?php

namespace App\Support;

use App\Models\DayClosing;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** D5: which business days still wait for their count. Days are shop-zone dates. */
final class ClosingDays
{
    /**
     * Yesterday, when it had a sale and has no standing closing; else null. A voided sale counts: its cash stays in that
     * day's drawer and the refund belongs to the day of the void (DayClosing::totals()).
     */
    public static function unclosedYesterday(): ?CarbonImmutable
    {
        $today = CarbonImmutable::now(ShopSetting::current()->time_zone)->startOfDay();
        $yesterday = $today->subDay();
        if (DayClosing::whereDate('business_date', $yesterday->toDateString())->whereNull('reopened_at')->exists()) {
            return null;
        }

        $sold = DB::table('sales')
            ->where('sold_at', '>=', $yesterday->toIso8601String())->where('sold_at', '<', $today->toIso8601String())
            ->exists();

        return $sold ? $yesterday : null;
    }
}

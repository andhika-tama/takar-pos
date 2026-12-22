<?php

namespace App\Support;

use App\Models\DayClosing;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** D5, D6: which business days are locked and which still wait for their count. Days are shop-zone dates. */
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

    /**
     * CLOSE-2: whether a day from $from to $to still waits for its blind count, so its cash must not show. That is today,
     * and any day with a sale, whatever its method or cashier and even if voided, without a standing closing. A day
     * without sales (a holiday) does not wait. An open end counts as waiting. Dates start at midnight in the shop zone.
     */
    public static function anyUncounted(?CarbonImmutable $from, ?CarbonImmutable $to): bool
    {
        if (! $from || ! $to) {
            return true;
        }

        $zone = ShopSetting::current()->time_zone;
        $today = CarbonImmutable::now($zone)->startOfDay();
        if ($today->betweenIncluded($from, $to) && DayClosing::where('business_date', $today->toDateString())->whereNull('reopened_at')->doesntExist()) {
            return true;
        }

        return DB::table('sales as s')
            ->where('s.sold_at', '>=', $from->toIso8601String())->where('s.sold_at', '<', $to->addDay()->toIso8601String())
            ->whereNotExists(fn ($query) => $query->from('day_closings as d')->whereNull('d.reopened_at')
                ->whereRaw('d.business_date = (s.sold_at AT TIME ZONE ?::text)::date', [$zone]))
            ->exists();
    }

    /**
     * Today and the six days before it, newest first. `closing` and `totals` are null until the day is locked, and again
     * after a reopen, so no figure of an open day can reach a page (CLOSE-2).
     *
     * @return list<array{date: CarbonImmutable, closing: ?DayClosing, totals: ?array{sales: int, tunai: int, qris: int, refunds: int, omzet: int}}>
     */
    public static function lastSevenDays(): array
    {
        $today = CarbonImmutable::now(ShopSetting::current()->time_zone)->startOfDay();
        $closings = DayClosing::with('countedBy:id,name')->whereNull('reopened_at')
            ->whereBetween('business_date', [$today->subDays(6)->toDateString(), $today->toDateString()])
            ->get()->keyBy(fn (DayClosing $closing) => $closing->business_date->toDateString());

        return array_map(function (int $ago) use ($today, $closings) {
            $closing = $closings->get($today->subDays($ago)->toDateString());

            return ['date' => $today->subDays($ago), 'closing' => $closing, 'totals' => $closing?->totals()];
        }, range(0, 6));
    }
}

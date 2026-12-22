<?php

namespace App\Livewire\Concerns;

use App\Models\Product;
use App\Models\ShopSetting;
use App\Support\MarginGuard;
use App\Support\Money;
use App\Support\SalesReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/** What Beranda and Laporan both show: omzet against the period before, and the MRG-1 flag. */
trait ComparesPeriods
{
    /** This week and this month, each to date against the same days of the one before. */
    private function weekAndMonth(SalesReport $report, CarbonImmutable $today): array
    {
        $weekStart = $today->startOfWeek(CarbonImmutable::MONDAY);
        $lastMonth = $today->startOfMonth()->subMonthNoOverflow();
        $lastMonthTo = $lastMonth->addDays(min($today->day, $lastMonth->daysInMonth) - 1);

        return [
            $this->kpi(__('This week'), $this->sum($report, $weekStart, $today), $this->sum($report, $weekStart->subWeek(), $today->subWeek()),
                fn (int $p) => __(':percent% from last week', ['percent' => $p]), __('No sales last week to compare with')),
            $this->kpi(__('This month'), $this->sum($report, $today->startOfMonth(), $today), $this->sum($report, $lastMonth, $lastMonthTo),
                fn (int $p) => __(':percent% from last month', ['percent' => $p]), __('No sales last month to compare with')),
        ];
    }

    private function sum(SalesReport $report, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return array_sum($report->revenue(CarbonPeriod::create($from, $to), 'day'));
    }

    /** MRG-1: ids of the listed products with a unit below the minimum margin. @return array<int, true> */
    private function lowMargin(Collection $products): array
    {
        $min = ShopSetting::current()->min_margin_bp;

        return $products->keyBy('id')->filter(fn (Product $product) => MarginGuard::check($product, $min) !== [])
            ->map(fn () => true)->all();
    }

    /** @return array{label: string, money: bool, amount: int, previous: int, change: ?int, trend: 'up'|'down'|null, comparison: string} */
    private function kpi(string $label, int $amount, int $previous, Closure $changed, string $none, bool $money = true): array
    {
        $change = Money::changePercent($amount, $previous);

        return [
            'label' => $label,
            'money' => $money,
            'amount' => $amount,
            'previous' => $previous,
            'change' => $change,
            'trend' => $change > 0 ? 'up' : ($change < 0 ? 'down' : null),
            'comparison' => $change === null ? $none : $changed(abs($change)),
        ];
    }
}

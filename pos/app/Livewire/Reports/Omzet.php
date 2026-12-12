<?php

namespace App\Livewire\Reports;

use App\Models\ShopSetting;
use App\Support\SalesReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/** RPT-2: monthly omzet for a calendar year, the cumulative counter and the PPh Final estimate. */
class Omzet extends Component
{
    #[Url]
    public $year = '';

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function render(SalesReport $report): View
    {
        $zone = ShopSetting::current()->time_zone;
        $thisYear = CarbonImmutable::now($zone)->year;
        // An unreadable year falls back to this year, so a tampered value cannot break the page.
        $year = filter_var($this->year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: $thisYear;
        $first = DB::table('sales')->min('sold_at');
        $firstYear = $first ? CarbonImmutable::parse($first)->setTimezone($zone)->year : $thisYear;

        $months = array_map(fn (array $m) => $m + [
            'name' => CarbonImmutable::create($year, $m['month'], 1)->translatedFormat('F'),
        ], $report->omzetByMonth($year));

        return view('livewire.reports.omzet', [
            'selected' => $year,
            'years' => range(max($thisYear, $year), min($firstYear, $year)),
            'months' => $months,
            'total' => end($months)['cumulative'],
            'pph' => array_sum(array_column($months, 'pph')),
            'overLimit' => end($months)['over_limit'],
        ])->title(__('Omzet'));
    }
}

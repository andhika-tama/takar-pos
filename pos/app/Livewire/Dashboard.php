<?php

namespace App\Livewire;

use App\Models\Product;
use App\Models\ShopSetting;
use App\Support\Backup;
use App\Support\MarginGuard;
use App\Support\Money;
use App\Support\ReviewNotices;
use App\Support\SalesReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

/**
 * RPT-1: the Owner's home. Omzet today, this week and this month, each against the previous period; a revenue chart by
 * day, week or month with the previous window as a dashed line; top 10 products, sales by hour and gross margin per
 * product over the chart's window. All net of voids and returns.
 */
class Dashboard extends Component
{
    /** Bars per grain: few enough that each bar stays a usable tap target at 360 px. */
    private const WINDOWS = ['day' => 7, 'week' => 6, 'month' => 6];

    /** DESIGN.md heatmap steps 1..5 (0 = no sales). */
    private const HEAT = [
        0 => 'border border-line bg-surface text-fg-muted',
        1 => 'bg-primary-subtle text-fg',
        2 => 'bg-heat-2 text-fg',
        3 => 'bg-heat-3 text-fg',
        4 => 'bg-heat-4 text-on-primary',
        5 => 'bg-primary-strong text-on-primary',
    ];

    #[Url]
    public $grain = 'day';

    public function boot(): void
    {
        // A Kasir's home is the till: the page load redirects there, and any Livewire update is refused.
        if (Gate::denies('owner') && ! app(HandleRequests::class)->isLivewireRequest()) {
            abort(new RedirectResponse(route('pos')));
        }

        Gate::authorize('owner');
    }

    public function render(SalesReport $report): View
    {
        // Written back: a public property shadows the view's $grain, so a crafted ?grain[]= must not survive.
        $grain = $this->grain = is_string($this->grain) && array_key_exists($this->grain, self::WINDOWS) ? $this->grain : 'day';
        $today = CarbonImmutable::now(ShopSetting::current()->time_zone)->startOfDay();
        $from = match ($grain) {
            'day' => $today->subDays(self::WINDOWS['day'] - 1),
            'week' => $today->startOfWeek(CarbonImmutable::MONDAY)->subWeeks(self::WINDOWS['week'] - 1),
            'month' => $today->startOfMonth()->subMonths(self::WINDOWS['month'] - 1),
        };
        $period = CarbonPeriod::create($from, $today);
        // The previous window has the same grain and length and ends the day before this one starts.
        $previous = CarbonPeriod::create($from->sub(self::WINDOWS[$grain], $grain), $from->subDay());
        $heatmap = $report->hourlyHeatmap($period);

        // Each KPI is compared to date: the same weekday last week, last week up to the same weekday, last month up to the same day.
        $sum = fn (CarbonImmutable $a, CarbonImmutable $b) => array_sum($report->revenue(CarbonPeriod::create($a, $b), 'day'));
        $weekStart = $today->startOfWeek(CarbonImmutable::MONDAY);
        $lastMonth = $today->startOfMonth()->subMonthNoOverflow();
        $lastMonthTo = $lastMonth->addDays(min($today->day, $lastMonth->daysInMonth) - 1);
        // Sales not voided on one day: the heatmap of a one-day period holds them all under that weekday.
        $count = fn (CarbonImmutable $day) => array_sum(array_merge(...$report->hourlyHeatmap(CarbonPeriod::create($day, $day))));

        return view('livewire.dashboard', [
            'notices' => $this->notices(),
            'lastBackupAt' => Backup::lastSuccessfulAt(),
            'timeZone' => ShopSetting::current()->time_zone,
            'kpis' => [
                $this->kpi(__('Today'), $sum($today, $today), $sum($today->subWeek(), $today->subWeek()),
                    fn (int $p) => __(':percent% from the same day last week', ['percent' => $p]), __('No sales on the same day last week to compare with')),
                $this->kpi(__('This week'), $sum($weekStart, $today), $sum($weekStart->subWeek(), $today->subWeek()),
                    fn (int $p) => __(':percent% from last week', ['percent' => $p]), __('No sales last week to compare with')),
                $this->kpi(__('This month'), $sum($today->startOfMonth(), $today), $sum($lastMonth, $lastMonthTo),
                    fn (int $p) => __(':percent% from last month', ['percent' => $p]), __('No sales last month to compare with')),
                $this->kpi(__('Transactions today'), $count($today), $count($today->subWeek()),
                    fn (int $p) => __(':percent% from the same day last week', ['percent' => $p]), __('No sales on the same day last week to compare with'), money: false),
            ],
            'grain' => $grain,
            'window' => match ($grain) {
                'day' => __('Last 7 days'),
                'week' => __('Last 6 weeks'),
                'month' => __('Last 6 months'),
            },
            'bars' => $this->bars($report->revenue($period, $grain), $report->revenue($previous, $grain), $grain),
            'top' => $top = $report->topProducts($period),
            'lowMargin' => $this->lowMargin($top),
            'margins' => $report->marginByProduct($period),
            ...$this->heat($heatmap),
        ])->title(__('Home'));
    }

    /**
     * What needs the Owner's action, shown at the top (DESIGN.md notices slot): open stock gaps and rejected sales (REV-3),
     * and no backup in the last 48 hours (OPS-3).
     *
     * @return list<array{tone: 'warning'|'danger', text: string, href: string, action: string}>
     */
    private function notices(): array
    {
        $backup = Backup::warning();

        return [
            ...ReviewNotices::list(),
            ...($backup ? [['tone' => 'warning', 'text' => $backup, 'href' => route('data'), 'action' => __('Review')]] : []),
        ];
    }

    /** MRG-1: ids of the top products with a unit below the minimum margin. One query for the whole short list. @return array<int, true> */
    private function lowMargin(array $top): array
    {
        return Product::with('units')->findMany(array_column($top, 'product_id'))
            ->filter(fn (Product $product) => MarginGuard::check($product) !== [])
            ->mapWithKeys(fn (Product $product) => [$product->id => true])->all();
    }

    /** @return array{label: string, money: bool, amount: int, previous: int, change: ?int, trend: 'up'|'down'|null, comparison: string} */
    private function kpi(string $label, int $amount, int $previous, \Closure $changed, string $none, bool $money = true): array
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

    /**
     * One entry per period, paired with the same position in the previous window. bar and line are SVG heights in
     * thousandths of the chart, scaled to the highest value of both series.
     *
     * @return list<array{amount: int, previous: int, short: string, text: string, bar: int, line: int}>
     */
    private function bars(array $series, array $previous, string $grain): array
    {
        $max = max(1, ...array_values($series), ...array_values($previous));

        return array_map(function (string $start, int $amount, int $before) use ($grain, $max) {
            $at = CarbonImmutable::parse($start);
            $label = match ($grain) {
                'day' => $at->translatedFormat('D, j M'),
                'week' => __('Week of :date', ['date' => $at->translatedFormat('j M')]),
                'month' => $at->translatedFormat('F Y'),
            };

            return [
                'amount' => $amount,
                'previous' => $before,
                'short' => $at->translatedFormat($grain === 'month' ? 'M' : 'j M'),
                'text' => $label.' · '.rupiah($amount).' · '.__('previous period :amount', ['amount' => rupiah($before)]),
                'bar' => intdiv($amount * 1000, $max),
                'line' => intdiv($before * 1000, $max),
            ];
        }, array_keys($series), array_values($series), array_values($previous));
    }

    /** Heatmap rows from the first to the last hour with sales, each cell with its step, and the legend of steps in use. */
    private function heat(array $heatmap): array
    {
        $values = array_merge(...array_map('array_values', $heatmap));
        $nonZero = array_values(array_filter($values));
        sort($nonZero);
        // Step by quantile of the non-zero counts: the share of counts below this one, in fifths.
        $step = fn (int $count) => $count === 0 ? 0 : 1 + intdiv(5 * count(array_filter($nonZero, fn ($v) => $v < $count)), count($nonZero));

        $legend = [];
        foreach ($nonZero as $count) {
            $legend[$step($count)] = [$legend[$step($count)][0] ?? $count, $count];
        }
        ksort($legend);

        $hours = array_keys(array_filter(array_map(null, ...array_values($heatmap)), fn ($row) => array_sum((array) $row) > 0));
        $rows = [];
        if ($hours) {
            foreach (range(min($hours), max($hours)) as $hour) {
                $rows[$hour] = array_map(fn (array $day) => ['count' => $day[$hour], 'class' => self::HEAT[$step($day[$hour])]], $heatmap);
            }
        }

        return [
            'heatRows' => $rows,
            'heatLegend' => array_map(fn (int $s, array $range) => ['class' => self::HEAT[$s], 'range' => $range[0] === $range[1] ? (string) $range[0] : $range[0].'–'.$range[1]], array_keys($legend), $legend),
            'weekdays' => array_map(fn (int $d) => CarbonImmutable::parse('2026-01-04')->addDays($d)->translatedFormat('D'), range(1, 7)),
        ];
    }
}

<?php

namespace App\Livewire;

use App\Http\Controllers\Api\SyncSalesController;
use App\Models\Product;
use App\Models\RejectedSync;
use App\Models\ShopSetting;
use App\Models\StockGap;
use App\Support\Backup;
use App\Support\ClosingDays;
use App\Support\MarginGuard;
use App\Support\Money;
use App\Support\RestockSummary;
use App\Support\ReviewNotices;
use App\Support\SalesReport;
use App\Support\StockFilter;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

/**
 * RPT-1, REDESIGN.md 7.3: the Owner's home. Today's omzet, gross profit and sales, this month, a revenue chart by day,
 * week or month, today's busy hours, what needs attention and today's best sellers. The chart against the previous
 * window, top 10, the weekday heatmap and margin per product are kept below until Laporan takes them.
 * All net of voids and returns.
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
        $zone = ShopSetting::current()->time_zone;
        $now = CarbonImmutable::now($zone);
        $todayPeriod = CarbonPeriod::create($today, $today);
        $lastWeek = CarbonPeriod::create($today->subWeek(), $today->subWeek());

        // Each KPI is compared to date: the same weekday last week, last week up to the same weekday, last month up to the same day.
        $sum = fn (CarbonImmutable $a, CarbonImmutable $b) => array_sum($report->revenue(CarbonPeriod::create($a, $b), 'day'));
        $weekStart = $today->startOfWeek(CarbonImmutable::MONDAY);
        $lastMonth = $today->startOfMonth()->subMonthNoOverflow();
        $lastMonthTo = $lastMonth->addDays(min($today->day, $lastMonth->daysInMonth) - 1);
        // Sales not voided on one day: the heatmap of a one-day period holds them all under that weekday.
        $count = fn (CarbonImmutable $day) => array_sum(array_merge(...$report->hourlyHeatmap(CarbonPeriod::create($day, $day))));
        $sameDay = fn (int $p) => __(':percent% from last :day', ['percent' => $p, 'day' => $now->translatedFormat('l')]);

        $hourly = $report->hourlyHeatmap($todayPeriod)[$today->dayOfWeekIso];
        $todaySales = array_sum($hourly);
        $profit = $report->grossProfit($todayPeriod);
        $top = $report->topProducts($period);
        $best = $report->topProducts($todayPeriod, 5);
        // One load for both lists: MRG-1 badges and the base unit of what sold.
        $products = Product::with('units')->findMany(array_unique(array_column([...$top, ...$best], 'product_id')))->keyBy('id');
        $lastBackupAt = Backup::lastSuccessfulAt();
        $series = $report->revenue($period, $grain);

        return view('livewire.dashboard', [
            'greeting' => $this->greeting($now->hour),
            'today' => $now->translatedFormat('l, j F Y'),
            'time' => $now->format('H.i'),
            'notices' => $this->notices(),
            'lastBackup' => $lastBackupAt ? waktu($lastBackupAt, $zone) : null,
            'profit' => [
                'margin' => $profit['margin'],
                'percent' => $profit['revenue'] > 0 ? number_format($profit['margin'] * 100 / $profit['revenue'], 1, ',', '.') : null,
                'change' => Money::changePercent($profit['margin'], $report->grossProfit($lastWeek)['margin']),
            ],
            'columns' => $this->columns($series, $grain),
            'average' => $this->short(intdiv(array_sum($series) * 2 + count($series), count($series) * 2)),
            'hours' => $this->busyHours($hourly),
            'best' => array_map(function (array $row) use ($products) {
                $unit = $products[$row['product_id']]->units->firstWhere('factor', 1);

                return $row + ['sold' => angka($row['quantity']).' '.$unit?->name];
            }, $best),
            'kpis' => [
                $this->kpi(__('Omzet today'), $sum($today, $today), $sum($today->subWeek(), $today->subWeek()),
                    $sameDay, __('No sales on the same day last week to compare with')),
                $this->kpi(__('This week'), $sum($weekStart, $today), $sum($weekStart->subWeek(), $today->subWeek()),
                    fn (int $p) => __(':percent% from last week', ['percent' => $p]), __('No sales last week to compare with')),
                $this->kpi(__('This month'), $sum($today->startOfMonth(), $today), $sum($lastMonth, $lastMonthTo),
                    fn (int $p) => __(':percent% from last month', ['percent' => $p]), __('No sales last month to compare with')),
                $this->kpi(__('Sales count'), $todaySales, $count($today->subWeek()),
                    $sameDay, __('No sales on the same day last week to compare with'), money: false),
            ],
            'grain' => $grain,
            'window' => match ($grain) {
                'day' => __('Last 7 days'),
                'week' => __('Last 6 weeks'),
                'month' => __('Last 6 months'),
            },
            'bars' => $this->bars($series, $report->revenue($previous, $grain), $grain),
            'top' => $top,
            'lowMargin' => $this->lowMargin($products),
            'margins' => $report->marginByProduct($period),
            ...$this->heat($heatmap),
        ])->title(__('Home'));
    }

    private function greeting(int $hour): string
    {
        $name = auth()->user()->name;

        return match (true) {
            $hour < 11 => __('Good morning, :name', ['name' => $name]),
            $hour < 15 => __('Good afternoon, :name', ['name' => $name]),
            $hour < 19 => __('Good evening, :name', ['name' => $name]),
            default => __('Good night, :name', ['name' => $name]),
        };
    }

    /**
     * "Perlu perhatian": what is open, in REDESIGN.md 7.3 order, and nothing for a zero.
     *
     * @return list<array{tone: 'danger'|'warning'|'primary'|'neutral', icon: string, text: string, sub: ?string, href: string}>
     */
    private function notices(): array
    {
        $notices = [];
        $add = function (string $tone, string $icon, string $text, ?string $sub, string $route, array $query = []) use (&$notices) {
            $notices[] = ['tone' => $tone, 'icon' => $icon, 'text' => $text, 'sub' => $sub, 'href' => route($route, $query)];
        };

        if ($rejected = RejectedSync::openCount()) {
            $latest = RejectedSync::standing()->whereDoesntHave('resolution')->with('device')->latest('received_at')->latest('id')->first();
            $add('danger', 'circle-x', ReviewNotices::rejectedText($rejected),
                ($latest->device?->label ?? __('Unknown device')).' · '.__(SyncSalesController::MESSAGES[$latest->reason_code] ?? $latest->reason_code), 'sales.rejected');
        }
        if ($gaps = StockGap::openCount()) {
            $names = Product::whereIn('id', StockGap::where('status', 'open')->select('product_id'))->orderBy('name')->pluck('name')->all();
            $add('warning', 'triangle-alert', ReviewNotices::gapsText($gaps), $this->names($names, count($names)), 'stock.gaps');
        }
        if ($low = StockFilter::lowOrOut()->count()) {
            $names = StockFilter::lowOrOut()->orderBy('stock_on_hand')->orderBy('name')->limit(3)->pluck('name')->all();
            $add('warning', 'package', __(':count products running out', ['count' => angka($low)]), $this->names($names, $low), 'products',
                ['filter' => StockFilter::low()->exists() ? 'menipis' : 'habis']);
        }
        $advice = RestockSummary::summary();
        if ($advice['count']) {
            $add('primary', 'truck', __('Restock advice is ready'),
                __(':count products · about :amount', ['count' => angka($advice['count']), 'amount' => rupiah($advice['cost'])]), 'restock');
        }
        if ($day = ClosingDays::unclosedYesterday()) {
            $add('neutral', 'clock', __('Yesterday is not closed yet'), $day->translatedFormat('l j M'), 'closing');
        }
        if ($backup = Backup::warning()) {
            $add('warning', 'database', $backup, null, 'data');
        }

        return $notices;
    }

    /** The first three names, then how many more. */
    private function names(array $names, int $total): string
    {
        $shown = array_slice($names, 0, 3);

        return implode(', ', $shown).($total > count($shown) ? ', '.__('+:count more', ['count' => angka($total - count($shown))]) : '');
    }

    /** D2: sales per hour today, 07 to 20 and any other hour that has one. @return array<int, int> */
    private function busyHours(array $hourly): array
    {
        return array_filter($hourly, fn (int $count, int $hour) => ($hour >= 7 && $hour <= 20) || $count > 0, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The home chart: one column per period, its height as a share of the highest. The last is the running one.
     *
     * @return list<array{label: string, letter: string, short: string, text: string, share: float, current: bool}>
     */
    private function columns(array $series, string $grain): array
    {
        $max = max(1, ...array_values($series));
        $last = array_key_last($series);

        return array_map(function (string $start, int $amount) use ($grain, $max, $last) {
            $at = CarbonImmutable::parse($start);
            $current = $start === $last;

            return [
                'label' => match (true) {
                    $current => match ($grain) {
                        'day' => __('Today'),
                        'week' => __('This week'),
                        'month' => __('This month'),
                    },
                    $grain === 'day' => $at->translatedFormat('D'),
                    default => $at->translatedFormat($grain === 'week' ? 'j M' : 'M'),
                },
                'letter' => mb_substr($at->translatedFormat($grain === 'month' ? 'F' : 'l'), 0, 1),
                'short' => $this->short($amount),
                'text' => $at->translatedFormat(match ($grain) {
                    'day' => 'D, j M',
                    'week' => 'j M',
                    'month' => 'F Y',
                }).' '.rupiah($amount),
                'share' => round(max(0, $amount) / $max, 3),
                'current' => $current,
            ];
        }, array_keys($series), array_values($series));
    }

    /** A value small enough to sit above a bar: 2,31 jt, 850 rb. */
    private function short(int $amount): string
    {
        return match (true) {
            $amount >= 999_500 => __(':number M', ['number' => number_format($amount / 1_000_000, 2, ',', '.')]),
            $amount >= 1000 => __(':number K', ['number' => angka((int) round($amount / 1000))]),
            default => angka($amount),
        };
    }

    /** MRG-1: ids of the listed products with a unit below the minimum margin. @return array<int, true> */
    private function lowMargin(Collection $products): array
    {
        $min = ShopSetting::current()->min_margin_bp;

        return $products->filter(fn (Product $product) => MarginGuard::check($product, $min) !== [])
            ->map(fn () => true)->all();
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

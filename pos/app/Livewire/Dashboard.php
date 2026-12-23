<?php

namespace App\Livewire;

use App\Http\Controllers\Api\SyncSalesController;
use App\Livewire\Concerns\ComparesPeriods;
use App\Models\Product;
use App\Models\RejectedSync;
use App\Models\ShopSetting;
use App\Models\StockGap;
use App\Support\Backup;
use App\Support\ClosingDays;
use App\Support\Money;
use App\Support\RestockSummary;
use App\Support\ReviewNotices;
use App\Support\SalesReport;
use App\Support\Setup;
use App\Support\StockFilter;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

/**
 * RPT-1, REDESIGN.md 7.3: the Owner's home. Today's omzet, gross profit and sales, this month, a revenue chart by day,
 * week or month, today's busy hours, what needs attention and today's best sellers.
 * All net of voids and returns.
 */
class Dashboard extends Component
{
    use ComparesPeriods;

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
        $grain = $this->grain = is_string($this->grain) && array_key_exists($this->grain, SalesReport::WINDOWS) ? $this->grain : 'day';
        $zone = ShopSetting::current()->time_zone;
        $now = CarbonImmutable::now($zone);
        $today = $now->startOfDay();
        $todayPeriod = CarbonPeriod::create($today, $today);
        $lastWeek = CarbonPeriod::create($today->subWeek(), $today->subWeek());

        // Each KPI is compared to date: the same weekday last week, last week up to the same weekday, last month up to the same day.
        [$week, $month] = $this->weekAndMonth($report, $today);
        $sameDay = fn (int $p) => __(':percent% from last :day', ['percent' => $p, 'day' => $now->translatedFormat('l')]);

        $hourly = $report->hourlyHeatmap($todayPeriod)[$today->dayOfWeekIso];
        $todaySales = array_sum($hourly);
        $profit = $report->grossProfit($todayPeriod);
        $best = $report->topProducts($todayPeriod, 5);
        // One load for the MRG-1 badges and the base unit of what sold.
        $products = Product::with('units')->findMany(array_column($best, 'product_id'))->keyBy('id');
        $lastBackupAt = Backup::lastSuccessfulAt();
        $series = $report->revenue(SalesReport::window($grain, $today), $grain);

        return view('livewire.dashboard', [
            'setup' => Setup::steps(),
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
                $this->kpi(__('Omzet today'), $this->sum($report, $today, $today), $this->sum($report, $today->subWeek(), $today->subWeek()),
                    $sameDay, __('No sales on the same day last week to compare with')),
                $week,
                $month,
                $this->kpi(__('Sales count'), $todaySales, $report->salesCount($lastWeek),
                    $sameDay, __('No sales on the same day last week to compare with'), money: false),
            ],
            'grain' => $grain,
            'lowMargin' => $this->lowMargin($products),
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
            $names = StockFilter::lowOrOut()->orderBy('stock_on_hand')->orderBy('name')->orderBy('id')->limit(3)->pluck('name')->all();
            $add('warning', 'package', __(':count products running out', ['count' => angka($low)]), $this->names($names, $low), 'products', ['filter' => 'perlu']);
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
}

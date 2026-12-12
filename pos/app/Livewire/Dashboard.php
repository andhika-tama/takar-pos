<?php

namespace App\Livewire;

use App\Models\ShopSetting;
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
 * RPT-1: the Owner's home. Omzet today, this week and this month; a revenue chart by day, week or month; top 10
 * products, sales by hour and gross margin per product over the chart's window. All net of voids and returns.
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
        $grain = array_key_exists($this->grain, self::WINDOWS) ? $this->grain : 'day';
        $today = CarbonImmutable::now(ShopSetting::current()->time_zone)->startOfDay();
        $from = match ($grain) {
            'day' => $today->subDays(self::WINDOWS['day'] - 1),
            'week' => $today->startOfWeek(CarbonImmutable::MONDAY)->subWeeks(self::WINDOWS['week'] - 1),
            'month' => $today->startOfMonth()->subMonths(self::WINDOWS['month'] - 1),
        };
        $period = CarbonPeriod::create($from, $today);
        $heatmap = $report->hourlyHeatmap($period);

        return view('livewire.dashboard', [
            'notices' => $this->notices(),
            'kpis' => [
                __('Today') => array_sum($report->revenue(CarbonPeriod::create($today, $today), 'day')),
                __('This week') => array_sum($report->revenue(CarbonPeriod::create($today->startOfWeek(CarbonImmutable::MONDAY), $today), 'week')),
                __('This month') => array_sum($report->revenue(CarbonPeriod::create($today->startOfMonth(), $today), 'month')),
            ],
            'grain' => $grain,
            'window' => match ($grain) {
                'day' => __('Last 7 days'),
                'week' => __('Last 6 weeks'),
                'month' => __('Last 6 months'),
            },
            'bars' => $this->bars($report->revenue($period, $grain), $grain),
            'top' => $report->topProducts($period),
            'margins' => $report->marginByProduct($period),
            ...$this->heat($heatmap),
        ])->title(__('Home'));
    }

    /**
     * What needs the Owner's action, shown at the top (DESIGN.md notices slot). Tasks 33 and 37 add entries here.
     *
     * @return list<array{tone: 'warning'|'danger', text: string, href: string, action: string}>
     */
    private function notices(): array
    {
        return [];
    }

    /** @return list<array{short: string, text: string, percent: int}> bar height as an integer percent of the highest */
    private function bars(array $series, string $grain): array
    {
        $max = max(1, ...array_values($series));

        return array_map(function (string $start, int $amount) use ($grain, $max) {
            $at = CarbonImmutable::parse($start);
            $label = match ($grain) {
                'day' => $at->translatedFormat('D, j M'),
                'week' => __('Week of :date', ['date' => $at->translatedFormat('j M')]),
                'month' => $at->translatedFormat('F Y'),
            };

            return [
                'short' => $at->translatedFormat($grain === 'month' ? 'M' : 'j M'),
                'text' => $label.' · '.rupiah($amount),
                'percent' => intdiv($amount * 100, $max),
            ];
        }, array_keys($series), array_values($series));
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

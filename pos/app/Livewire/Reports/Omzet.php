<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\ComparesPeriods;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Support\Money;
use App\Support\SalesReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * RPT-1, RPT-2, REDESIGN.md 7.7: Laporan. Three tabs over one window (the last days, weeks or months, or a calendar
 * year): omzet and profit with the year's PPh Final estimate, margin per product, and the busy hours. All net of voids
 * and returns.
 */
class Omzet extends Component
{
    use ComparesPeriods;

    /** REDESIGN.md 7.7 heatmap steps 1..5 (0 = no sales). */
    private const HEAT = [
        0 => 'border border-line bg-surface text-fg-muted',
        1 => 'bg-primary-subtle text-fg',
        2 => 'bg-heat-2 text-fg',
        3 => 'bg-heat-3 text-fg',
        4 => 'bg-heat-4 text-on-primary',
        5 => 'bg-primary-strong text-on-primary',
    ];

    #[Url]
    public $tab = '';

    #[Url]
    public $grain = 'year';

    #[Url]
    public $year = '';

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function render(SalesReport $report): View
    {
        // Written back: public properties shadow the view's variables, so a crafted ?tab[]= must not survive.
        $tab = $this->tab = in_array($this->tab, ['produk', 'jam'], true) ? $this->tab : '';
        $grain = $this->grain = in_array($this->grain, ['day', 'week', 'month'], true) ? $this->grain : 'year';
        $zone = ShopSetting::current()->time_zone;
        $today = CarbonImmutable::now($zone)->startOfDay();
        // An unreadable year falls back to this year, so a tampered value cannot break the page.
        $year = filter_var($this->year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: $today->year;
        $period = $grain === 'year' ? CarbonPeriod::create("$year-01-01", "$year-12-31") : SalesReport::window($grain, $today);

        return view('livewire.reports.omzet', [
            'selected' => $year,
            // Only what differs from the default, so an untouched report keeps the menu's links.
            'tabQuery' => array_filter(['grain' => $grain === 'year' ? null : $grain, 'year' => $year === $today->year ? null : $year]),
            'window' => match ($grain) {
                'day' => __('Last 7 days'),
                'week' => __('Last 6 weeks'),
                'month' => __('Last 6 months'),
                'year' => (string) $year,
            },
            // The sales of the window, for the Excel download.
            'export' => ['from' => $period->getStartDate()->toDateString(), 'to' => min($period->getEndDate()->toDateString(), $today->toDateString())],
            ...$this->years($grain, $year, $today),
            ...match ($tab) {
                'produk' => ['margins' => $report->marginByProduct($period)],
                'jam' => $this->heat($report->hourlyHeatmap($period)),
                default => $this->omzet($report, $grain, $year, $period, $today),
            },
        ])->title(__('Reports'));
    }

    /** The year picker: from the first sale to this year, and the one asked for. */
    private function years(string $grain, int $year, CarbonImmutable $today): array
    {
        if ($grain !== 'year') {
            return [];
        }

        $first = DB::table('sales')->min('sold_at');
        $firstYear = $first ? CarbonImmutable::parse($first)->setTimezone($today->timezone)->year : $today->year;

        return ['years' => range(max($today->year, $year), min($firstYear, $year))];
    }

    /** The first tab: the D19 cards, the chart, the year's tax figures and the best products. */
    private function omzet(SalesReport $report, string $grain, int $year, CarbonPeriod $period, CarbonImmutable $today): array
    {
        if ($grain === 'year') {
            $months = array_map(fn (array $m) => $m + [
                'name' => CarbonImmutable::create($year, $m['month'], 1)->translatedFormat('F'),
            ], $report->omzetByMonth($year));
            $series = array_combine(array_map(fn (int $m) => sprintf('%d-%02d-01', $year, $m), range(1, 12)), array_column($months, 'omzet'));
        } else {
            $series = $report->revenue($period, $grain);
        }

        $omzet = array_sum($series);
        $best = null;
        if ($series && max($series) > 0) {
            $at = CarbonImmutable::parse(array_search(max($series), $series, true));
            $best = [
                'label' => match ($grain) {
                    'day' => $at->translatedFormat('D, j M'),
                    'week' => __('Week of :date', ['date' => $at->translatedFormat('j M')]),
                    'month' => $at->translatedFormat('F Y'),
                    'year' => $at->translatedFormat('F'),
                },
                'amount' => max($series),
            ];
        }

        // D19: the year so far against the year before up to the same date; a past year is compared whole.
        $change = null;
        if ($grain === 'year') {
            $from = CarbonImmutable::parse("$year-01-01", $today->timezone);
            $to = $today->min($from->endOfYear())->startOfDay();
            if ($to >= $from) {
                $change = Money::changePercent(
                    $this->sum($report, $from, $to),
                    $this->sum($report, $from->subYear(), $year === $today->year ? $to->subYearNoOverflow() : $from->subDay()),
                );
            }
        }

        $top = $report->topProducts($period);

        return [
            'cards' => [
                'omzet' => $omzet,
                'profit' => $report->grossProfit($period),
                'sales' => $report->salesCount($period),
                'change' => $change,
                'best' => $best,
            ],
            'top' => $top,
            'lowMargin' => $this->lowMargin(Product::with('units')->findMany(array_column($top, 'product_id'))),
            ...($grain === 'year' ? [
                'months' => $months,
                'thisDay' => $today,
                'columns' => $this->yearColumns($months, $year, $today),
                'pph' => array_sum(array_column($months, 'pph')),
                'overLimit' => end($months)['over_limit'],
            ] : [
                'bars' => $this->bars($series, $report->revenue($this->previous($grain, $period), $grain), $grain),
                'compare' => $this->weekAndMonth($report, $today),
            ]),
        ];
    }

    /** The window of the same grain and length that ends the day before this one starts. */
    private function previous(string $grain, CarbonPeriod $period): CarbonPeriod
    {
        $from = CarbonImmutable::instance($period->getStartDate());

        return CarbonPeriod::create($from->sub(SalesReport::WINDOWS[$grain], $grain), $from->subDay());
    }

    /**
     * Twelve columns in millions of rupiah: a height as a share of the best month, the best and the running month marked.
     *
     * @return list<array{label: string, letter: string, value: string, text: string, share: float, best: bool, running: bool}>
     */
    private function yearColumns(array $months, int $year, CarbonImmutable $today): array
    {
        $max = max(1, ...array_column($months, 'omzet'));

        return array_map(function (array $m) use ($max, $year, $today) {
            $millions = $m['omzet'] / 1_000_000;

            return [
                'label' => CarbonImmutable::create($year, $m['month'], 1)->translatedFormat('M'),
                'letter' => mb_substr($m['name'], 0, 1),
                'value' => $m['omzet'] === 0 ? '' : number_format($millions, $millions < 9.95 ? 1 : 0, ',', '.'),
                'text' => $m['name'].' '.rupiah($m['omzet']),
                'share' => round(max(0, $m['omzet']) / $max, 3),
                'best' => $m['omzet'] === $max,
                'running' => $year === $today->year && $m['month'] === $today->month,
            ];
        }, $months);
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

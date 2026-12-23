<?php

namespace App\Support;

use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * RPT-1, RPT-2: read-only sales figures. Every figure is net of voids and returns, counted in the ORIGINAL sale's
 * business period (sold_at in the shop zone), and excludes tax. Periods are inclusive shop-zone dates; weeks start Monday.
 */
final class SalesReport
{
    /** PPh Final (PP 55/2022): individuals pay nothing on the first Rp500.000.000 of yearly omzet, then 0,5%. */
    public const PPH_FREE_OMZET = 500_000_000;

    public const PPH_RATE_BP = 50;

    /** Above this yearly omzet the PPh Final 0,5% scheme no longer applies. */
    public const PPH_SCHEME_LIMIT = 4_800_000_000;

    /** Periods per grain on Beranda and Laporan: few enough that each bar stays a usable tap target at 360 px. */
    public const WINDOWS = ['day' => 7, 'week' => 6, 'month' => 6];

    private string $zone;

    public function __construct()
    {
        $this->zone = ShopSetting::current()->time_zone;
    }

    /** The last WINDOWS periods of the grain, ending today. */
    public static function window(string $grain, CarbonImmutable $today): CarbonPeriod
    {
        $back = self::WINDOWS[$grain] - 1;

        return CarbonPeriod::create(match ($grain) {
            'day' => $today->subDays($back),
            'week' => $today->startOfWeek(CarbonImmutable::MONDAY)->subWeeks($back),
            'month' => $today->startOfMonth()->subMonths($back),
        }, $today);
    }

    /** Sales of the period that were not voided; a returned sale still counts. */
    public function salesCount(CarbonPeriod $period): int
    {
        return array_sum(array_merge(...$this->hourlyHeatmap($period)));
    }

    /** @return array<string, int> period start (Y-m-d) => net revenue, with empty periods as 0 */
    public function revenue(CarbonPeriod $period, string $grain): array
    {
        $grain = in_array($grain, ['day', 'week', 'month'], true) ? $grain : throw new \InvalidArgumentException('grain must be day, week or month.');

        $rows = DB::query()->fromSub($this->lines($period), 'l')
            // date_trunc('week') starts on Monday (ISO).
            ->selectRaw('date_trunc(?::text, l.sold_at AT TIME ZONE ?::text)::date::text AS period, SUM(l.net) AS revenue', [$grain, $this->zone])
            ->groupBy('period')
            ->pluck('revenue', 'period');

        $series = [];
        $last = $this->periodStart($period->getEndDate(), $grain);
        for ($at = $this->periodStart($period->getStartDate(), $grain); $at <= $last; $at = $at->add(1, $grain)) {
            $series[$at->toDateString()] = (int) ($rows[$at->toDateString()] ?? 0);
        }

        return $series;
    }

    /** @return list<array{product_id: int, name: string, quantity: int, revenue: int, margin: int}> quantity in base units */
    public function topProducts(CarbonPeriod $period, int $limit = 10): array
    {
        return $this->products($period)->orderByDesc('revenue')->orderBy('name')->orderBy('product_id')->limit($limit)->get()
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'name' => $row->name,
                'quantity' => (int) $row->quantity,
                'revenue' => (int) $row->revenue,
                'margin' => (int) $row->margin,
            ])->all();
    }

    /** @return list<array{product_id: int, name: string, quantity: int, revenue: int, cost: int, margin: int}> highest margin first */
    public function marginByProduct(CarbonPeriod $period): array
    {
        return $this->products($period)->orderByDesc('margin')->orderBy('name')->orderBy('product_id')->get()
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'name' => $row->name,
                'quantity' => (int) $row->quantity,
                'revenue' => (int) $row->revenue,
                'cost' => (int) $row->cost,
                'margin' => (int) $row->margin,
            ])->all();
    }

    /** D1: the period's gross margin and the net revenue it comes from. @return array{margin: int, revenue: int} */
    public function grossProfit(CarbonPeriod $period): array
    {
        $row = DB::query()->fromSub($this->products($period), 'm')
            ->selectRaw('COALESCE(SUM(margin), 0) AS margin, COALESCE(SUM(revenue), 0) AS revenue')->first();

        return ['margin' => (int) $row->margin, 'revenue' => (int) $row->revenue];
    }

    /** @return array<int, array<int, int>> ISO weekday (1 = Senin) => hour 0..23 => sales not voided, in the shop zone */
    public function hourlyHeatmap(CarbonPeriod $period): array
    {
        $map = array_fill(1, 7, array_fill(0, 24, 0));

        [$start, $end] = $this->bounds($period);
        $rows = DB::table('sales as s')
            ->whereNotExists(fn (Builder $q) => $q->from('sale_corrections as c')->whereColumn('c.sale_id', 's.id')->where('c.type', 'void'))
            ->where('s.sold_at', '>=', $start)->where('s.sold_at', '<', $end)
            ->selectRaw('EXTRACT(ISODOW FROM s.sold_at AT TIME ZONE ?::text)::int AS weekday, EXTRACT(HOUR FROM s.sold_at AT TIME ZONE ?::text)::int AS hour, COUNT(*) AS sales', [$this->zone, $this->zone])
            ->groupBy('weekday', 'hour')
            ->get();

        foreach ($rows as $row) {
            $map[$row->weekday][$row->hour] = (int) $row->sales;
        }

        return $map;
    }

    /**
     * RPT-2: the calendar year by month. pph is 0,5% (half-up) of the part of cumulative omzet above Rp500.000.000
     * that falls in that month; over_limit once cumulative omzet passes Rp4.800.000.000. An estimate, not tax advice.
     *
     * @return list<array{month: int, omzet: int, cumulative: int, pph: int, over_limit: bool}>
     */
    public function omzetByMonth(int $year): array
    {
        $months = [];
        $cumulative = 0;
        foreach (array_values($this->revenue(CarbonPeriod::create("$year-01-01", "$year-12-31"), 'month')) as $i => $omzet) {
            $excessBefore = max(0, $cumulative - self::PPH_FREE_OMZET);
            $cumulative += $omzet;
            $months[] = [
                'month' => $i + 1,
                'omzet' => $omzet,
                'cumulative' => $cumulative,
                'pph' => Money::percentOf(max(0, $cumulative - self::PPH_FREE_OMZET) - $excessBefore, self::PPH_RATE_BP),
                'over_limit' => $cumulative > self::PPH_SCHEME_LIMIT,
            ];
        }

        return $months;
    }

    /** Sale lines of the period with what is left after corrections: net (rupiah) and base (base units). */
    private function lines(CarbonPeriod $period): Builder
    {
        [$start, $end] = $this->bounds($period);
        $corrected = DB::table('sale_correction_items')
            ->selectRaw('sale_item_id, SUM(net_amount) AS net, SUM(base_quantity) AS base')
            ->groupBy('sale_item_id');

        return DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->leftJoinSub($corrected, 'r', 'r.sale_item_id', '=', 'i.id')
            ->where('s.sold_at', '>=', $start)->where('s.sold_at', '<', $end)
            ->select('i.product_id', 'i.unit_cost', 's.sold_at')
            ->selectRaw('i.net_total - COALESCE(r.net, 0) AS net, i.base_quantity - COALESCE(r.base, 0) AS base');
    }

    private function products(CarbonPeriod $period): Builder
    {
        return DB::query()->fromSub($this->lines($period), 'l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->groupBy('l.product_id', 'p.name')
            ->havingRaw('SUM(l.base) > 0') // fully voided or returned products drop out
            ->selectRaw('l.product_id, p.name, SUM(l.base) AS quantity, SUM(l.net) AS revenue, SUM(l.base * l.unit_cost) AS cost, SUM(l.net - l.base * l.unit_cost) AS margin');
    }

    /** @return array{0: string, 1: string} the period's shop-zone day edges, with their offset so the DB session zone cannot shift them */
    private function bounds(CarbonPeriod $period): array
    {
        $day = fn ($date) => CarbonImmutable::createFromFormat('!Y-m-d', $date->toDateString(), $this->zone);

        return [$day($period->getStartDate())->toIso8601String(), $day($period->getEndDate())->addDay()->toIso8601String()];
    }

    private function periodStart($date, string $grain): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date->toDateString());

        return match ($grain) {
            'week' => $day->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $day->startOfMonth(),
            default => $day,
        };
    }
}

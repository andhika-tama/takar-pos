<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Livewire\Dashboard;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Money;
use App\Support\SalesReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RPT-1, RPT-5: the Owner's dashboard and the SalesReport figures behind it, all net of voids and returns. */
class DashboardTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    private Product $gula;

    private Product $kopi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create();
        $this->gula = Product::factory()->create(['name' => 'Gula Pasir', 'cost_price' => 700]);
        $this->gula->baseUnit()->update(['sell_price' => 1000]);
        $this->kopi = Product::factory()->create(['name' => 'Kopi Kapal Api', 'cost_price' => 200]);
        $this->kopi->baseUnit()->update(['sell_price' => 300]);
        ProductUnit::factory()->for($this->kopi)->create(['name' => 'renceng', 'factor' => 10, 'sell_price' => 2500]);
        StockMovement::record($this->gula, 1000, 'adjustment', $this->owner, 'Stok awal');
        StockMovement::record($this->kopi, 1000, 'adjustment', $this->owner, 'Stok awal');
    }

    private function at(string $time, string $zone = 'Asia/Jakarta'): void
    {
        $this->travelTo(CarbonImmutable::parse($time, $zone));
    }

    private function sellGula(int $quantity, array $request = []): Sale
    {
        return $this->sell($this->kasir, [[$this->gula->baseUnit()->refresh(), $quantity]], $request);
    }

    private function report(): SalesReport
    {
        return app(SalesReport::class);
    }

    private function days(string $from, string $to): CarbonPeriod
    {
        return CarbonPeriod::create($from, $to);
    }

    public function test_revenue_is_a_dense_series_net_of_voids_and_returns_and_without_tax(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);

        $this->at('2026-03-02 10:00');
        $this->sellGula(5); // net 5.000, tax 550
        $voided = $this->sellGula(2);
        $returned = $this->sellGula(4); // net 4.000
        $this->at('2026-03-04 09:00');
        $this->sellGula(1);

        // Corrections made later still net against the original sale's day.
        $this->at('2026-03-05 08:00');
        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $this->assertSame([
            '2026-03-01' => 0,
            '2026-03-02' => 8000,
            '2026-03-03' => 0,
            '2026-03-04' => 1000,
            '2026-03-05' => 0,
        ], $this->report()->revenue($this->days('2026-03-01', '2026-03-05'), 'day'));
    }

    public function test_revenue_groups_by_monday_weeks_and_by_months(): void
    {
        $this->at('2026-03-01 12:00'); // Sunday: the week of Monday 23 Feb
        $this->sellGula(1);
        $this->at('2026-03-02 12:00'); // Monday
        $this->sellGula(2);
        $this->at('2026-04-30 12:00');
        $this->sellGula(3);

        $this->assertSame([
            '2026-02-23' => 1000,
            '2026-03-02' => 2000,
            '2026-03-09' => 0,
        ], $this->report()->revenue($this->days('2026-02-24', '2026-03-10'), 'week'));

        $this->assertSame([
            '2026-02-01' => 0,
            '2026-03-01' => 3000,
            '2026-04-01' => 3000,
        ], $this->report()->revenue($this->days('2026-02-15', '2026-04-30'), 'month'));
    }

    /** Review Focus 4: a sale at Sunday 23:59 WIB is in that day, that Monday-start week and that month. */
    public function test_a_sale_at_sunday_2359_stays_in_that_day_week_and_month(): void
    {
        $this->at('2026-05-31 23:59'); // Sunday, last day of May
        $this->sellGula(1);
        $this->at('2026-06-01 00:00'); // Monday, first of June
        $this->sellGula(2);

        $report = $this->report();
        $this->assertSame(['2026-05-31' => 1000, '2026-06-01' => 2000], $report->revenue($this->days('2026-05-31', '2026-06-01'), 'day'));
        $this->assertSame(['2026-05-25' => 1000, '2026-06-01' => 2000], $report->revenue($this->days('2026-05-31', '2026-06-01'), 'week'));
        $this->assertSame(['2026-05-01' => 1000, '2026-06-01' => 2000], $report->revenue($this->days('2026-05-31', '2026-06-01'), 'month'));
        $this->assertSame(1, $report->hourlyHeatmap($this->days('2026-05-31', '2026-05-31'))[7][23]);
    }

    public function test_periods_follow_the_shop_zone_not_the_app_zone(): void
    {
        ShopSetting::current()->update(['time_zone' => 'Asia/Makassar']); // UTC+8; the app runs on Asia/Jakarta
        $this->at('2026-05-31 23:59', 'Asia/Makassar'); // 22.59 WIB
        $this->sellGula(1);
        $this->at('2026-06-01 00:30', 'Asia/Makassar'); // 23.30 WIB on Sunday, but Monday 1 June in the shop
        $this->sellGula(2);

        $report = $this->report();
        $this->assertSame(['2026-05-31' => 1000, '2026-06-01' => 2000], $report->revenue($this->days('2026-05-31', '2026-06-01'), 'day'));
        $this->assertSame(['2026-05-25' => 1000, '2026-06-01' => 2000], $report->revenue($this->days('2026-05-31', '2026-06-01'), 'week'));
        $this->assertSame(['2026-05-01' => 1000, '2026-06-01' => 2000], $report->revenue($this->days('2026-05-31', '2026-06-01'), 'month'));

        $heatmap = $report->hourlyHeatmap($this->days('2026-05-31', '2026-06-01'));
        $this->assertSame(1, $heatmap[7][23]);
        $this->assertSame(1, $heatmap[1][0]);
        $this->assertSame(0, $heatmap[7][22]);
    }

    public function test_top_products_and_margin_are_net_of_returns_with_the_transaction_discount_allocated_by_line_value(): void
    {
        $this->at('2026-03-02 10:00');
        // Lines 3.000 (gula) and 2.500 (kopi renceng = 10 pcs); Rp550 off the transaction splits 300 and 250.
        $sale = $this->sell($this->kasir, [
            [$this->gula->baseUnit()->refresh(), 3],
            [$this->kopi->units()->where('factor', 10)->first(), 1],
        ], ['transaction_discount' => ['type' => 'nominal', 'value' => 550]]);
        $voided = $this->sellGula(9);
        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);
        $gulaLine = $sale->items->firstWhere('product_id', $this->gula->id);
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $gulaLine->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $period = $this->days('2026-03-02', '2026-03-02');
        $this->assertSame([
            ['product_id' => $this->kopi->id, 'name' => 'Kopi Kapal Api', 'quantity' => 10, 'revenue' => 2250, 'margin' => 250],
            ['product_id' => $this->gula->id, 'name' => 'Gula Pasir', 'quantity' => 2, 'revenue' => 1800, 'margin' => 400], // 2.700 - 900 returned
        ], $this->report()->topProducts($period));

        // Margin = net revenue - unit_cost per base unit x net base quantity; highest margin first.
        $this->assertSame([
            ['product_id' => $this->gula->id, 'name' => 'Gula Pasir', 'quantity' => 2, 'revenue' => 1800, 'cost' => 1400, 'margin' => 400],
            ['product_id' => $this->kopi->id, 'name' => 'Kopi Kapal Api', 'quantity' => 10, 'revenue' => 2250, 'cost' => 2000, 'margin' => 250],
        ], $this->report()->marginByProduct($period));
    }

    public function test_top_products_keeps_the_ten_best(): void
    {
        $this->at('2026-03-02 10:00');
        foreach (range(1, 11) as $i) {
            $product = Product::factory()->create(['name' => "Barang $i"]);
            $product->baseUnit()->update(['sell_price' => $i * 100]);
            StockMovement::record($product, 1, 'adjustment', $this->owner, 'Stok awal');
            $this->sell($this->kasir, [[$product->baseUnit()->refresh(), 1]]);
        }

        $top = $this->report()->topProducts($this->days('2026-03-02', '2026-03-02'));
        $this->assertCount(10, $top);
        $this->assertSame([1100, 200], [$top[0]['revenue'], $top[9]['revenue']]);
        $this->assertSame('Barang 11', $top[0]['name']);
        $this->assertSame('Barang 2', $top[9]['name']);
    }

    public function test_top_products_with_equal_revenue_and_name_keep_the_order_of_their_ids(): void
    {
        $this->at('2026-03-02 10:00');
        $twins = collect(range(1, 6))->map(function () {
            $product = Product::factory()->create(['name' => 'Kembar']);
            $product->baseUnit()->update(['sell_price' => 500]);
            StockMovement::record($product, 1, 'adjustment', $this->owner, 'Stok awal');

            return $product;
        });
        foreach ($twins->reverse() as $product) {
            $this->sell($this->kasir, [[$product->baseUnit()->refresh(), 1]]);
        }

        $this->assertSame($twins->pluck('id')->take(4)->all(),
            array_column($this->report()->topProducts($this->days('2026-03-02', '2026-03-02'), 4), 'product_id'));
    }

    public function test_heatmap_counts_sales_by_weekday_and_hour_without_voids(): void
    {
        $this->at('2026-03-02 10:15'); // Monday
        $this->sellGula(1);
        $this->sellGula(1);
        $voided = $this->sellGula(1);
        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);
        $this->at('2026-03-07 19:59'); // Saturday
        $this->sellGula(1);

        $heatmap = $this->report()->hourlyHeatmap($this->days('2026-03-02', '2026-03-08'));
        $this->assertSame(range(1, 7), array_keys($heatmap));
        $this->assertSame(range(0, 23), array_keys($heatmap[1]));
        $this->assertSame(2, $heatmap[1][10]);
        $this->assertSame(1, $heatmap[6][19]);
        $this->assertSame(3, array_sum(array_map('array_sum', $heatmap)));
    }

    /** Sales around Sunday 13 Dec 2026: this week Mon 7..Sun 13, last week Mon 30 Nov..Sun 6 Dec. */
    private function sellAroundTheWeek(): void
    {
        $this->at('2026-12-01 10:00'); // Tuesday last week, this month
        $this->sellGula(6);
        $this->at('2026-12-06 10:00'); // Sunday last week: the same weekday as today
        $this->sellGula(2);
        $this->at('2026-12-07 10:00'); // Monday this week
        $this->sellGula(1);
        $this->at('2026-12-13 10:00'); // Sunday, today
        $this->sellGula(3);
        $this->at('2026-12-13 12:00');
    }

    public function test_the_owner_sees_the_dashboard_with_kpis_chart_and_lists(): void
    {
        $this->sellAroundTheWeek();

        $this->actingAs($this->owner)->get('/')->assertOk()
            ->assertSeeLivewire(Dashboard::class)
            ->assertSeeInOrder([__('Omzet today'), 'Rp3.000', __('This month'), 'Rp12.000', __('this week :amount', ['amount' => 'Rp4.000'])])
            ->assertSee('Gula Pasir')
            ->assertDontSee(__('Sales by hour'))
            ->assertDontSee(__('Gross margin per product'))
            ->assertSee('id="notices"', false);
    }

    /** REDESIGN.md 7.3: today vs the same weekday last week, this week vs last week and this month vs last month, both to the same day. */
    public function test_kpis_compare_with_the_previous_period(): void
    {
        $this->sellAroundTheWeek();

        $kpis = Livewire::actingAs($this->owner)->test(Dashboard::class)->viewData('kpis');

        $this->assertSame([[3000, 2000, 50], [4000, 8000, -50], [12000, 0, null]], array_map(fn (array $k) => [$k['amount'], $k['previous'], $k['change']], array_slice($kpis, 0, 3)));
        $this->assertSame([
            __(':percent% from last :day', ['percent' => 50, 'day' => 'Minggu']),
            __(':percent% from last week', ['percent' => 50]),
            __('No sales last month to compare with'),
        ], array_column(array_slice($kpis, 0, 3), 'comparison'));
        $this->assertSame(['up', 'down', null], array_column(array_slice($kpis, 0, 3), 'trend'));
    }

    public function test_dashboard_shows_todays_transaction_count(): void
    {
        $this->at('2026-12-06 10:00'); // the same weekday last week
        $this->sellGula(1);
        $this->at('2026-12-13 09:00');
        $this->sellGula(1);
        $this->sellGula(1);
        app(CorrectSale::class)->void($this->sellGula(1), 'Salah input', $this->owner);
        $this->at('2026-12-13 12:00');

        $kpi = Livewire::actingAs($this->owner)->test(Dashboard::class)->viewData('kpis')[3];

        $this->assertSame([2, 1, 100, false], [$kpi['amount'], $kpi['previous'], $kpi['change'], $kpi['money']]);
        // The count's own value and, in the same card, its badge: a bare "100%" is also a bar width further down.
        $this->assertMatchesRegularExpression(
            // Within the one card (no </dl> between); Livewire puts comment markers between the elements.
            '~'.__('Sales count').'</dt>\\s*<dd class="tk-stat__value">2</dd>(?:(?!</dl>).)*?tk-badge--success(?:(?!</dl>).)*?<span class="sr-only">'.__('Up').'</span>100%\\s*</span>~s',
            $this->actingAs($this->owner)->get('/')->getContent(),
        );
    }

    public function test_percent_change_is_whole_percent_half_up_and_null_without_a_previous_value(): void
    {
        $this->assertSame(25, Money::changePercent(10_000, 8_000));
        $this->assertSame(-25, Money::changePercent(6_000, 8_000));
        $this->assertSame(0, Money::changePercent(8_000, 8_000));
        $this->assertSame(1, Money::changePercent(201, 200)); // 0,5% rounds up
        $this->assertSame(-1, Money::changePercent(199, 200));
        $this->assertNull(Money::changePercent(5_000, 0));
    }

    /** Beranda keeps its own chart by day, week or month; the chart against the previous window is in OmzetReportTest. */
    public function test_the_grain_switches_the_chart_and_ignores_unknown_values(): void
    {
        $this->at('2026-12-13 10:00');
        $this->sellGula(3);

        Livewire::actingAs($this->owner)->test(Dashboard::class)
            ->assertSee(__('Omzet, 7 days'))
            ->set('grain', 'week')->assertSee(__('Omzet, 6 weeks'))
            ->set('grain', 'month')->assertSee(__('Omzet, 6 months'))
            ->set('grain', 'year')->assertOk()->assertSee(__('Omzet, 7 days'));
    }

    public function test_the_home_chart_nets_voids_and_returns_in_its_bars_values_and_average(): void
    {
        $this->gula->baseUnit()->update(['sell_price' => 100_000]);
        $this->at('2026-12-11 10:00'); // Friday
        $this->sellGula(20);
        $this->at('2026-12-12 10:00'); // Saturday: 6 sold, 1 back, and a sale of 9 voided
        $returned = $this->sellGula(6);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);
        app(CorrectSale::class)->void($this->sellGula(9), 'Salah input', $this->owner);
        $this->at('2026-12-13 10:00'); // Sunday, today
        $this->sell($this->kasir, [[$this->kopi->baseUnit()->refresh(), 3]]);

        $page = Livewire::actingAs($this->owner)->test(Dashboard::class);
        $columns = $page->viewData('columns');

        $this->assertSame(['0', '0', '0', '0', '2,00 jt', '500 rb', '900'], array_column($columns, 'short'));
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 1.0, 0.25, 0.0], array_column($columns, 'share')); // 900 of 2.000.000 rounds to 0
        $this->assertSame(['Sab, 12 Des Rp500.000', 'Min, 13 Des Rp900'], array_slice(array_column($columns, 'text'), 5));
        $this->assertSame([false, true], array_slice(array_column($columns, 'current'), 5));
        $this->assertSame('357 rb', $page->viewData('average')); // 2.500.900 / 7
    }

    public function test_a_day_without_sales_shows_empty_states(): void
    {
        // A shop that has never sold gets the setup page instead (SetupTest).
        $this->at('2026-03-01 10:00');
        $this->sellGula(1);
        $this->at('2026-03-10 10:00');

        $this->actingAs($this->owner)->get('/')->assertOk()
            ->assertSee('Rp0')
            ->assertSee(__('No sales today yet.'));
    }

    public function test_a_kasir_is_sent_to_the_till_and_cannot_call_the_component(): void
    {
        $this->actingAs($this->kasir)->get('/')->assertRedirect('/pos');

        $html = $this->actingAs($this->owner)->get('/')->getContent();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $html, $match));

        $this->actingAs($this->kasir)->withHeaders(['X-Livewire' => '1'])
            ->postJson(app(HandleRequests::class)->getUpdateUri(), [
                '_token' => csrf_token(),
                'components' => [[
                    'snapshot' => html_entity_decode($match[1]),
                    'updates' => (object) ['grain' => 'week'],
                    'calls' => [],
                ]],
            ])->assertForbidden();
    }

    /** components.css sizes the figure by its longest word. */
    public function test_a_stat_card_knows_its_longest_word(): void
    {
        $this->blade('<x-stat label="Laba" value="Rugi Rp12.345.678.901" />')->assertSee('--chars: 16', false);
    }
}

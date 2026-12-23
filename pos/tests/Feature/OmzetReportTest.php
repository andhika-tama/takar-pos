<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Livewire\Dashboard;
use App\Livewire\Reports\Omzet;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\SalesReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RPT-2, RPT-5: monthly omzet, the cumulative-year counter and the PPh Final estimate. */
class OmzetReportTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create();
    }

    /** One sale of one item at the given price, sold at the given shop time. */
    private function sellFor(int $price, string $at, string $zone = 'Asia/Jakarta'): Sale
    {
        $this->travelTo(CarbonImmutable::parse($at, $zone));
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => $price]);
        StockMovement::record($product, 1, 'adjustment', $this->owner, 'Stok awal');

        return $this->sell($this->kasir, [[$product->baseUnit()->refresh(), 1]]);
    }

    private function months(int $year): array
    {
        return app(SalesReport::class)->omzetByMonth($year);
    }

    public function test_twelve_months_with_cumulative_omzet_and_no_pph_up_to_500_million(): void
    {
        $this->sellFor(300_000_000, '2026-01-15 10:00');
        $this->sellFor(200_000_000, '2026-03-15 10:00');
        $this->sellFor(999, '2025-12-31 23:59'); // last year

        $months = $this->months(2026);

        $this->assertCount(12, $months);
        $this->assertSame(range(1, 12), array_column($months, 'month'));
        $this->assertSame([300_000_000, 0, 200_000_000, 0], array_slice(array_column($months, 'omzet'), 0, 4));
        $this->assertSame(500_000_000, $months[11]['cumulative']);
        $this->assertSame(array_fill(0, 12, 0), array_column($months, 'pph'));
        $this->assertSame(array_fill(0, 12, false), array_column($months, 'over_limit'));
    }

    public function test_pph_is_half_a_percent_of_the_part_above_500_million_in_each_month(): void
    {
        $this->sellFor(400_000_000, '2026-01-10 10:00');
        $this->sellFor(200_000_000, '2026-02-10 10:00'); // 100.000.000 above the threshold
        $this->sellFor(1_001, '2026-03-10 10:00'); // 0,5% of 1.001 = 5,005, half-up 5
        $this->sellFor(1_100, '2026-04-10 10:00'); // 5,5 -> 6

        $months = $this->months(2026);

        $this->assertSame([0, 500_000, 5, 6, 0], array_slice(array_column($months, 'pph'), 0, 5));
        $this->assertSame(600_002_101, $months[11]['cumulative']);
    }

    public function test_omzet_is_net_of_voids_and_returns_against_the_sale_month_and_excludes_tax(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);
        $kept = $this->sellFor(10_000, '2026-01-31 23:59'); // tax 1.100 is not omzet
        $voided = $this->sellFor(5_000, '2026-01-20 10:00');

        $this->travelTo(CarbonImmutable::parse('2026-02-02 10:00', 'Asia/Jakarta'));
        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);
        $returned = $this->sellFor(7_000, '2026-02-03 10:00');
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $this->assertSame([10_000, 0, 0], array_slice(array_column($this->months(2026), 'omzet'), 0, 3));
        $this->assertSame(1_100, $kept->tax_amount);
    }

    public function test_warning_only_above_4_8_billion(): void
    {
        $this->sellFor(4_800_000_000, '2026-01-10 10:00');
        $this->sellFor(1, '2026-02-10 10:00');

        $months = $this->months(2026);

        $this->assertFalse($months[0]['over_limit']);
        $this->assertTrue($months[1]['over_limit']);
        $this->assertSame(21_500_000, $months[0]['pph']); // 0,5% of 4.300.000.000
    }

    public function test_the_page_shows_the_year_with_the_estimate_label_and_the_warning(): void
    {
        $this->sellFor(4_800_000_001, '2026-02-10 10:00');
        $this->sellFor(250_000, '2025-06-10 10:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));

        $this->actingAs($this->owner)->get('/reports/omzet')->assertOk()
            ->assertSeeLivewire(Omzet::class)
            ->assertSee('Rp4.800.000.001')
            ->assertSee('Rp21.500.000') // the February estimate, rounded half-up from 21.500.000,005
            ->assertSee(__('Estimated PPh Final 0,5%'))
            ->assertSee(__('Not tax advice.'))
            ->assertSee(__('Cumulative omzet is above Rp4.800.000.000. Check with a tax adviser whether you still qualify for PPh Final 0,5%.'));

        Livewire::actingAs($this->owner)->test(Omzet::class)
            ->set('year', 2025)->assertSee('Rp250.000')->assertDontSee('Rp4.800.000.001')
            ->assertDontSee(__('Cumulative omzet is above Rp4.800.000.000. Check with a tax adviser whether you still qualify for PPh Final 0,5%.'))
            ->set('year', 'abc')->assertOk()->assertSee('Rp4.800.000.001');
    }

    /** A product with a price and a cost, so profit is known. */
    private function product(string $name, int $price, int $cost): Product
    {
        $product = Product::factory()->create(['name' => $name, 'cost_price' => $cost]);
        $product->baseUnit()->update(['sell_price' => $price]);
        StockMovement::record($product, 1000, 'adjustment', $this->owner, 'Stok awal');

        return $product;
    }

    private function sellAt(string $at, Product $product, int $quantity): Sale
    {
        $this->travelTo(CarbonImmutable::parse($at, 'Asia/Jakarta'));

        return $this->sell($this->kasir, [[$product->baseUnit()->refresh(), $quantity]]);
    }

    /** One voided sale and one with a unit returned, both at the given time. */
    private function correct(string $at, Product $product): void
    {
        app(CorrectSale::class)->void($this->sellAt($at, $product, 50), 'Salah input', $this->owner);
        $returned = $this->sellAt($at, $product, 2);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);
    }

    private function laporan(array $query = [])
    {
        return Livewire::withQueryParams($query)->actingAs($this->owner)->test(Omzet::class);
    }

    /** D19: this year against last year up to the same date, and the best month. */
    public function test_the_year_cards_compare_to_the_same_date_last_year_and_name_the_best_month(): void
    {
        $gula = $this->product('Gula Pasir', 1000, 700);
        $this->sellAt('2025-03-10 10:00', $gula, 4);
        $this->sellAt('2025-12-14 10:00', $gula, 100); // after the same date: not compared
        $this->sellAt('2026-03-10 10:00', $gula, 5);
        $this->correct('2026-04-10 10:00', $gula); // 1 unit left of 52
        $this->sellAt('2026-12-13 10:00', $gula, 2);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Jakarta'));

        $cards = $this->laporan()->viewData('cards');

        $this->assertSame(8000, $cards['omzet']);
        $this->assertSame(['margin' => 2400, 'revenue' => 8000], $cards['profit']);
        $this->assertSame(3, $cards['sales']); // the voided sale is not a transaction, the returned one is
        $this->assertSame(100, $cards['change']); // 8.000 against 4.000
        $this->assertSame(['label' => 'Maret', 'amount' => 5000], $cards['best']);
        $this->laporan()->assertSee(__(':percent% from :year, same period', ['percent' => 100, 'year' => 2025]));

        // A past year is compared whole.
        $past = $this->laporan(['year' => 2025])->viewData('cards');
        $this->assertSame([104_000, null, 'Desember'], [$past['omzet'], $past['change'], $past['best']['label']]);
    }

    public function test_a_day_week_or_month_window_has_its_own_cards_without_a_year_comparison(): void
    {
        $gula = $this->product('Gula Pasir', 1000, 700);
        $this->sellAt('2026-12-01 10:00', $gula, 9); // before the 7 days
        $this->sellAt('2026-12-08 10:00', $gula, 3);
        $this->correct('2026-12-13 10:00', $gula);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Jakarta'));

        $cards = $this->laporan(['grain' => 'day'])->viewData('cards');

        $this->assertSame([4000, 2, null], [$cards['omzet'], $cards['sales'], $cards['change']]);
        $this->assertSame(['margin' => 1200, 'revenue' => 4000], $cards['profit']);
        $this->assertSame(['label' => 'Sel, 8 Des', 'amount' => 3000], $cards['best']);
        $this->assertNull($this->laporan(['grain' => 'day', 'year' => 2025])->viewData('cards')['change']);
    }

    public function test_an_empty_window_has_no_best_period(): void
    {
        $this->assertNull($this->laporan()->viewData('cards')['best']);
    }

    public function test_beranda_and_laporan_show_the_same_profit_for_the_same_sales_with_a_void_and_a_return(): void
    {
        $gula = $this->product('Gula Pasir', 1000, 700);
        $this->sellAt('2026-12-13 09:00', $gula, 6);
        $this->correct('2026-12-13 10:00', $gula);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Jakarta'));

        $beranda = Livewire::actingAs($this->owner)->test(Dashboard::class)->viewData('profit')['margin'];

        $this->assertSame(2100, $beranda);
        foreach (['day', 'week', 'month', 'year'] as $grain) {
            $this->assertSame($beranda, $this->laporan(['grain' => $grain])->viewData('cards')['profit']['margin'], $grain);
        }
    }

    /** Sales around Sunday 13 Dec 2026: this week Mon 7..Sun 13, last week Mon 30 Nov..Sun 6 Dec. */
    private function sellAroundTheWeek(): void
    {
        $gula = $this->product('Gula Pasir', 1000, 700);
        $this->sellAt('2026-12-01 10:00', $gula, 6); // Tuesday last week, this month
        $this->sellAt('2026-12-06 10:00', $gula, 2); // Sunday last week: the same weekday as today
        $this->sellAt('2026-12-07 10:00', $gula, 1); // Monday this week
        $this->sellAt('2026-12-13 10:00', $gula, 3); // Sunday, today
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Jakarta'));
    }

    public function test_the_report_compares_this_week_and_this_month_with_the_previous_one(): void
    {
        $this->sellAroundTheWeek();

        $compare = $this->laporan(['grain' => 'week'])->viewData('compare');

        $this->assertSame([[4000, 8000, -50], [12000, 0, null]], array_map(fn (array $k) => [$k['amount'], $k['previous'], $k['change']], $compare));
        $this->assertSame([
            __(':percent% from last week', ['percent' => 50]),
            __('No sales last month to compare with'),
        ], array_column($compare, 'comparison'));
        $this->assertSame(['down', null], array_column($compare, 'trend'));
        $this->laporan(['grain' => 'week'])->assertSee(__(':percent% from last week', ['percent' => 50]));
    }

    public function test_the_chart_is_svg_with_bars_and_the_previous_period_as_a_dashed_line(): void
    {
        $this->sellAroundTheWeek();

        $component = $this->laporan(['grain' => 'day']);

        // Current window Mon 7..Sun 13 Dec; previous window Mon 30 Nov..Sun 6 Dec.
        $this->assertSame([1000, 0, 0, 0, 0, 0, 3000], array_column($component->viewData('bars'), 'amount'));
        $this->assertSame([0, 6000, 0, 0, 0, 0, 2000], array_column($component->viewData('bars'), 'previous'));

        $html = $component->html();
        $this->assertMatchesRegularExpression('/<svg[^>]*role="img"/', $html);
        $this->assertStringContainsString('<title', $html);
        $this->assertSame(7, substr_count($html, 'class="fill-primary"'));
        $this->assertMatchesRegularExpression('/<polyline[^>]*class="fill-none stroke-chart-prev"[^>]*stroke-width="2"[^>]*stroke-dasharray=/', $html);

        $component->set('grain', 'month');
        $this->assertSame([0, 0, 0, 0, 0, 12000], array_column($component->viewData('bars'), 'amount'));
        $this->assertSame([0, 0, 0, 0, 0, 0], array_column($component->viewData('bars'), 'previous'));
    }

    public function test_the_grain_switches_the_chart_and_ignores_unknown_values(): void
    {
        $gula = $this->product('Gula Pasir', 1000, 700);
        $this->sellAt('2026-12-13 10:00', $gula, 3);

        $this->laporan(['grain' => 'day'])
            ->assertSee(__('Last 7 days'))
            ->set('grain', 'week')->assertSee(__('Last 6 weeks'))
            ->set('grain', 'month')->assertSee(__('Last 6 months'))
            ->set('grain', 'decade')->assertOk()->assertSet('grain', 'year')->assertDontSee(__('Last 6 months'));
    }

    public function test_the_tabs_show_products_and_busy_hours_for_the_window(): void
    {
        $this->sellAroundTheWeek();

        $this->actingAs($this->owner)->get('/reports/omzet?tab=produk')->assertOk()
            ->assertSee(__('Gross margin per product'))->assertSee('Gula Pasir')->assertDontSee(__('Sales by hour'));
        $this->actingAs($this->owner)->get('/reports/omzet?tab=jam')->assertOk()
            ->assertSee(__('Sales by hour'))->assertDontSee(__('Gross margin per product'));
        $this->actingAs($this->owner)->get('/reports/omzet')->assertOk()
            ->assertSee(__('Products with the highest omzet'))->assertSee('Gula Pasir')->assertDontSee(__('Sales by hour'));
    }

    public function test_an_empty_report_shows_empty_states(): void
    {
        foreach (['', 'produk', 'jam'] as $tab) {
            $this->laporan(['tab' => $tab, 'grain' => 'day'])->assertSee(__('No sales in this period yet.'));
        }
    }

    /** The tabs are plain links, so they carry the window that was picked. */
    public function test_the_tabs_keep_the_picked_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Jakarta'));
        $link = fn (array $query) => 'href="'.e(route('reports.omzet', $query)).'"';
        // A real request: the tabs are drawn for the page's own path.
        $page = fn (string $query) => $this->actingAs($this->owner)->get('/reports/omzet'.$query)->assertOk();

        $page('?grain=day')->assertSee($link(['tab' => 'produk', 'grain' => 'day']), false)->assertSee($link(['grain' => 'day']), false);
        $page('?tab=produk&year=2025')->assertSee($link(['tab' => 'jam', 'year' => 2025]), false);
        $page('?grain=decade&year=abc')->assertSee($link(['tab' => 'produk']), false);
    }

    public function test_products_with_the_same_margin_and_name_are_listed_by_id(): void
    {
        $products = Product::factory()->count(30)->create(['name' => 'Sama', 'cost_price' => 500]);
        foreach ($products->reverse() as $product) {
            $product->baseUnit()->update(['sell_price' => 1000]);
            StockMovement::record($product, 1, 'adjustment', $this->owner, 'Stok awal');
            $this->sell($this->kasir, [[$product->baseUnit()->refresh(), 1]]);
        }
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();

        // Groups by hashing instead of sorting on the id, so equal rows arrive in no order of their own.
        DB::statement('SET LOCAL enable_sort = off');

        $rows = app(SalesReport::class)->marginByProduct(CarbonPeriod::create($today, $today));

        $this->assertSame($products->modelKeys(), array_column($rows, 'product_id'));
    }

    public function test_a_top_product_below_the_minimum_margin_is_flagged(): void
    {
        $thin = $this->product('Beras', 1000, 950);
        $fat = $this->product('Kopi', 1000, 500);
        $this->sellAt('2026-12-13 09:00', $thin, 2);
        $this->sellAt('2026-12-13 09:30', $fat, 1);

        $this->laporan()
            ->assertSee('5,0% · '.__('Low margin'))
            ->assertSee('50,0%')
            ->assertDontSee('50,0% · '.__('Low margin'));
    }

    public function test_crafted_query_values_fall_back(): void
    {
        $this->laporan(['tab' => ['x'], 'grain' => ['x'], 'year' => ['x']])->assertOk()->assertSet('tab', '')->assertSet('grain', 'year');
    }

    public function test_a_kasir_cannot_open_the_report_or_call_it(): void
    {
        $this->actingAs($this->kasir)->get('/reports/omzet')->assertForbidden();
        Livewire::actingAs($this->kasir)->test(Omzet::class)->assertForbidden();
    }
}

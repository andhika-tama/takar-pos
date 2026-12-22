<?php

namespace Tests\Feature;

use App\Actions\CloseDay;
use App\Actions\CorrectSale;
use App\Actions\ReopenDay;
use App\Livewire\Dashboard;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\ClosingDays;
use App\Support\RestockSummary;
use App\Support\SalesReport;
use App\Support\StockFilter;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** REDESIGN.md 7.3 and section 11, D1-D5: the figures on the Owner's home. */
class HomeTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    private Product $gula;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create(['name' => 'Bu Sari']);
        $this->kasir = User::factory()->kasir()->create();
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'Asia/Jakarta'));
        $this->gula = $this->product('Gula Pasir', price: 1000, cost: 700, stock: 100);
    }

    private function product(string $name, int $price = 1000, int $cost = 700, int $stock = 0, int $threshold = 0): Product
    {
        $product = Product::factory()->create(['name' => $name, 'cost_price' => $cost, 'low_stock_threshold' => $threshold]);
        $product->baseUnit()->update(['sell_price' => $price]);
        if ($stock > 0) {
            StockMovement::record($product, $stock, 'adjustment', $this->owner, 'Stok awal');
        }

        return $product->refresh();
    }

    private function sellGula(int $quantity, array $request = []): Sale
    {
        return $this->sell($this->kasir, [[$this->gula->baseUnit()->refresh(), $quantity]], $request);
    }

    /** 5 kept, 2 voided, 4 with 1 returned: 8 units net. */
    private function sellWithCorrections(): void
    {
        $this->sellGula(5);
        app(CorrectSale::class)->void($this->sellGula(2), 'Salah input', $this->owner);
        $returned = $this->sellGula(4);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);
    }

    private function home()
    {
        return Livewire::actingAs($this->owner)->test(Dashboard::class);
    }

    public function test_the_expected_cash_is_nowhere_in_the_page(): void
    {
        $this->sellGula(3);
        $this->sellGula(2, ['payment' => ['method' => 'qris', 'confirmed' => true]]);
        $closing = app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-19'), 500_000, 503_000, null, $this->owner);
        $this->assertSame(503_000, $closing->expected_cash);

        $html = $this->actingAs($this->owner)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('Rp5.000', $html); // the page does show the day's omzet
        $this->assertStringNotContainsString('503.000', $html);
        $this->assertStringNotContainsString('503000', $html);
        $this->assertStringNotContainsString('Tunai di laci', $html);
    }

    public function test_gross_profit_is_net_of_voids_and_returns(): void
    {
        $period = CarbonPeriod::create('2026-12-19', '2026-12-19');
        $this->assertSame(['margin' => 0, 'revenue' => 0], app(SalesReport::class)->grossProfit($period));

        $this->sellWithCorrections();

        $this->assertSame(['margin' => 2400, 'revenue' => 8000], app(SalesReport::class)->grossProfit($period));
    }

    public function test_the_cards_show_profit_margin_average_and_the_change_from_the_same_day_last_week(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->sellGula(4);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 14:30', 'Asia/Jakarta'));
        $this->sellWithCorrections();

        $this->home()
            ->assertSee('Selamat siang, Bu Sari')
            ->assertSee('Minggu, 20 Desember 2026 · data sampai 14.30')
            ->assertSeeInOrder(['Omzet hari ini', 'Rp8.000', '100% dari Minggu lalu', 'Laba kotor', 'Rp2.400', 'margin 30,0%', 'Transaksi', 'rata-rata Rp4.000', 'Bulan ini', 'Rp12.000']);
    }

    public function test_the_greeting_follows_the_shop_clock(): void
    {
        foreach (['10:59' => 'pagi', '11:00' => 'siang', '15:00' => 'sore', '19:00' => 'malam'] as $time => $word) {
            $this->travelTo(CarbonImmutable::parse("2026-12-19 $time", 'Asia/Jakarta'));
            $this->home()->assertSee("Selamat $word, Bu Sari");
        }
    }

    public function test_busy_hours_today_cover_7_to_20_and_any_other_hour_with_sales(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 05:10', 'Asia/Jakarta'));
        $this->sellGula(1);
        $this->travelTo(CarbonImmutable::parse('2026-12-19 09:00', 'Asia/Jakarta'));
        $this->sellGula(1);
        app(CorrectSale::class)->void($this->sellGula(1), 'Salah input', $this->owner);

        $hours = $this->home()->viewData('hours');

        $this->assertSame([5, ...range(7, 20)], array_keys($hours));
        $this->assertSame([1, 1, 0], [$hours[5], $hours[9], $hours[10]]);
    }

    public function test_best_sellers_today_are_five_by_omzet_with_their_base_unit(): void
    {
        foreach (range(1, 6) as $i) {
            $product = $this->product("Barang $i", price: $i * 100, stock: 1);
            $this->sell($this->kasir, [[$product->baseUnit(), 1]]);
        }

        $best = $this->home()->viewData('best');

        $this->assertSame(['Barang 6', 'Barang 5', 'Barang 4', 'Barang 3', 'Barang 2'], array_column($best, 'name'));
        $this->assertSame('1 '.$this->gula->baseUnit()->name, $best[0]['sold']);
    }

    public function test_low_and_out_of_stock_are_active_products_only(): void
    {
        $this->product('Menipis', stock: 2, threshold: 2);
        $this->product('Habis');
        $this->product('Cukup', stock: 3, threshold: 2);
        $this->product('Nonaktif')->forceFill(['deactivated_at' => now()])->save();
        $returned = $this->product('Kembali', stock: 1);
        $sale = $this->sell($this->kasir, [[$returned->baseUnit(), 1]]);
        $names = fn ($query) => $query->orderBy('name')->pluck('name')->all();

        $this->assertSame(['Habis', 'Kembali'], $names(StockFilter::out()));
        $this->assertSame(['Menipis'], $names(StockFilter::low()));
        $this->assertSame(['Habis', 'Kembali', 'Menipis'], $names(StockFilter::lowOrOut()));

        app(CorrectSale::class)->void($sale, 'Salah input', $this->owner);
        $this->assertSame(['Habis'], $names(StockFilter::out()));
    }

    public function test_restock_summary_counts_the_latest_successful_run_and_costs_it(): void
    {
        $this->assertSame(['count' => 0, 'cost' => 0], RestockSummary::summary());

        $this->forecast('succeeded', 9, now()->subDay());
        $this->forecast('succeeded', 3, now());
        $this->forecast('failed', 50, now());

        $this->assertSame(['count' => 1, 'cost' => 2100], RestockSummary::summary());
    }

    private function forecast(string $status, int $quantity, $at): void
    {
        $run = ForecastRun::create(['status' => $status, 'started_at' => $at, 'finished_at' => $at]);
        foreach ([$this->gula->id => $quantity, $this->product('Cukup '.$run->id)->id => 0] as $productId => $suggested) {
            $result = new ForecastResult([
                'status' => 'ok', 'forecast' => [], 'baseline' => [], 'suggested_quantity' => $suggested, 'on_hand_snapshot' => 0,
                'on_order_snapshot' => 0, 'pack_size_snapshot' => 1, 'purchase_unit_name' => 'pcs', 'base_unit_name' => 'pcs',
            ]);
            $result->forecast_run_id = $run->id;
            $result->product_id = $productId;
            $result->save();
        }
    }

    public function test_yesterday_is_unclosed_only_with_a_sale_and_no_standing_closing(): void
    {
        $voided = $this->sellGula(1); // 19 December
        $this->travelTo(CarbonImmutable::parse('2026-12-20 08:00', 'Asia/Jakarta'));
        $this->assertSame('2026-12-19', ClosingDays::unclosedYesterday()?->toDateString());

        $closing = app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-19'), 0, 1000, null, $this->owner);
        $this->assertNull(ClosingDays::unclosedYesterday());

        app(ReopenDay::class)->handle($closing, 'Hitung ulang', $this->owner);
        $this->assertNotNull(ClosingDays::unclosedYesterday());

        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);
        $this->assertNull(ClosingDays::unclosedYesterday(), 'a day with only a voided sale has nothing to count');
    }

    public function test_needs_attention_lists_what_is_open_and_says_so_when_nothing_is(): void
    {
        config(['takar.demo' => false]);
        $this->product('Telur', stock: 1, threshold: 5);
        $this->sellGula(1);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 08:00', 'Asia/Jakarta'));
        $this->forecast('succeeded', 3, now());

        $notices = $this->home()->viewData('notices');

        // The product helper in forecast() adds one empty product besides Telur.
        $this->assertSame(['warning', 'primary', 'neutral', 'warning'], array_column($notices, 'tone'));
        $this->assertSame(['2 produk hampir habis', 'Saran belanja siap', 'Kemarin belum tutup kasir', __('No backup yet.')], array_column($notices, 'text'));
        $this->assertSame('1 produk · perkiraan Rp2.100', $notices[1]['sub']);
        $this->assertSame('Sabtu 19 Des', $notices[2]['sub']);
        $this->home()->assertSee('Belum ada backup.')->assertDontSee('Semua beres');
    }
}

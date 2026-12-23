<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\CorrectSale;
use App\Actions\ReceiveStock;
use App\Jobs\RefreshForecasts;
use App\Livewire\Restock;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Support\Menu;
use App\Support\RestockReason;
use App\Support\RestockSummary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RST-2, RST-4, RST-5, RST-6, RST-7, UNIT-4: the restock page reads the latest good run and says why. */
class RestockPageTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
    }

    private function forecastRun(string $finishedAt, string $status = 'succeeded'): ForecastRun
    {
        $at = CarbonImmutable::parse($finishedAt, 'Asia/Jakarta');

        return ForecastRun::create(['status' => $status, 'started_at' => $at->subMinute(), 'finished_at' => $at, 'error' => $status === 'failed' ? 'Connection refused' : null]);
    }

    /** An unsaved result, enough for RestockReason. */
    private function forecastResult(array $override = []): ForecastResult
    {
        return new ForecastResult($override + [
            'status' => 'ok',
            'demand_class' => 'smooth',
            'method' => 'SBA',
            'forecast' => [12, 12, 12, 12],
            'baseline' => [11, 11, 11, 11],
            'weekly_rate' => 12.0,
            'suggested_quantity' => 24,
            'on_hand_snapshot' => 8,
            'on_order_snapshot' => 0,
            'lead_time_snapshot' => 5,
            'pack_size_snapshot' => 24,
            'purchase_unit_name' => 'dus',
            'base_unit_name' => 'pcs',
        ]);
    }

    private function store(ForecastRun $run, string $name, array $override = []): ForecastResult
    {
        $supplier = Supplier::factory()->create(['name' => 'CV Maju Jaya']);
        $product = Product::factory()->create(['name' => $name, 'supplier_id' => $supplier->id]);
        $result = $this->forecastResult($override);
        $result->forecast_run_id = $run->id;
        $result->product_id = $product->id;
        $result->save();

        return $result;
    }

    /** D4: Beranda, the menu and Belanja count the same rows, and Beranda costs them as Belanja does. */
    public function test_the_advice_counted_is_only_what_belanja_still_asks_about(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-09 08:00', 'Asia/Jakarta'));
        $run = $this->forecastRun('2026-11-09 02:00');
        $product = function (string $name, array $result = [], ?Supplier $supplier = null) use ($run): Product {
            $stored = $this->store($run, $name, $result);
            $product = Product::findOrFail($stored->product_id);
            $product->forceFill(['cost_price' => 100, 'supplier_id' => $supplier?->id ?? $product->supplier_id])->save();

            return $product;
        };
        // 25 pcs in a dus of 24 is 2 dus: 48 pcs. 5 pcs at a supplier's minimum of 10 is 10 pcs.
        $dus = $product('Dus', ['suggested_quantity' => 25]);
        $dus->update(['purchase_unit_id' => $dus->units()->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 1000])->id]);
        $product('Minimum', ['suggested_quantity' => 5], Supplier::factory()->create(['min_order_qty' => 10]));
        $product('Tanpa Supplier', ['suggested_quantity' => 3])->forceFill(['supplier_id' => null])->save();
        $drafted = $product('Draf', ['suggested_quantity' => 7]);
        SupplierOrder::create(['supplier_id' => $drafted->supplier_id, 'status' => 'draft', 'created_by' => $this->owner->id])
            ->items()->create(['product_unit_id' => $drafted->baseUnit()->id, 'quantity' => 7]);
        $product('Dipesan', ['suggested_quantity' => 7])->forceFill(['on_order' => 7])->save();
        $received = $product('Diterima', ['suggested_quantity' => 7]);
        app(ReceiveStock::class)->handle($received->supplier, [['product_unit_id' => $received->baseUnit()->id, 'quantity' => 1, 'unit_cost' => 100]], $this->owner);
        $product('Nonaktif', ['suggested_quantity' => 7])->forceFill(['deactivated_at' => now()])->save();
        $product('Cukup', ['suggested_quantity' => 0]);
        $product('Tanpa Lead Time', ['suggested_quantity' => 9, 'status' => 'missing_lead_time']);

        $this->assertSame(['count' => 3, 'cost' => (48 + 10 + 3) * 100], RestockSummary::summary());
        $this->assertSame(3, RestockSummary::count());
        $this->assertSame(3, Menu::for($this->owner)['restock']['tabs'][0]['count']);
        $this->actingAs($this->owner)->get('/')->assertSeeInOrder(['Saran belanja siap', '3 produk · perkiraan Rp6.100']);
        $page = Livewire::actingAs($this->owner)->test(Restock::class);
        $asked = $page->viewData('toOrder')->filter(fn (array $row) => ! $row['draftSupplierId'] && ! $row['inactive'] && $row['packs'] > 0);
        $this->assertSame(['Dus', 'Minimum', 'Tanpa Supplier'], $asked->pluck('name')->values()->all());
        $this->assertSame(RestockSummary::summary()['cost'], $asked->sum('estimate'));
        $this->assertSame(2, $page->viewData('suppliers')->sum('count'));
        $this->assertSame(['Tanpa Supplier'], $page->viewData('orphans')->pluck('name')->all());
    }

    public function test_reason_states_demand_lead_time_stock_and_quantity_in_the_purchase_unit(): void
    {
        $this->assertSame('Rata-rata terjual 12/minggu, lead time supplier 5 hari, stok 8 → pesan 1 dus (24 pcs)', RestockReason::for($this->forecastResult()));
        $this->assertSame('Rata-rata terjual 12/minggu, lead time supplier 5 hari, stok 8 → pesan 2 dus (48 pcs)', RestockReason::for($this->forecastResult(['suggested_quantity' => 48])));
        // A base unit as the purchase unit is not repeated.
        $this->assertSame('Rata-rata terjual 12/minggu, lead time supplier 5 hari, stok 8 → pesan 30 pcs', RestockReason::for($this->forecastResult(['suggested_quantity' => 30, 'pack_size_snapshot' => 1, 'purchase_unit_name' => 'pcs'])));
        // Rates round half-up to a whole number from 1, one decimal with a comma below 1; thousands use dots.
        $this->assertStringStartsWith('Rata-rata terjual 13/minggu', RestockReason::for($this->forecastResult(['weekly_rate' => 12.5])));
        $this->assertStringStartsWith('Rata-rata terjual 0,4/minggu', RestockReason::for($this->forecastResult(['weekly_rate' => 0.35])));
        $this->assertStringContainsString('stok 1.200 →', RestockReason::for($this->forecastResult(['on_hand_snapshot' => 1200])));
    }

    public function test_a_row_with_no_order_says_whether_none_is_needed_or_none_is_possible(): void
    {
        $this->assertSame('Rata-rata terjual 12/minggu, lead time supplier 5 hari, stok 80 → belum perlu pesan', RestockReason::for($this->forecastResult(['suggested_quantity' => 0, 'on_hand_snapshot' => 80])));
        $this->assertSame('Lead time supplier belum diisi, jadi jumlah pesan belum bisa dihitung. Isi lead time di data supplier.', RestockReason::for($this->forecastResult(['status' => 'missing_lead_time', 'suggested_quantity' => null, 'lead_time_snapshot' => null])));
    }

    public function test_under_eight_weeks_the_reason_says_data_belum_cukup_and_names_the_fallback(): void
    {
        $average = RestockReason::for($this->forecastResult(['status' => 'insufficient_data', 'demand_class' => null, 'method' => 'AVG', 'weekly_rate' => 3.0]));
        $this->assertSame('Pakai rata-rata minggu yang ada karena data belum cukup. Rata-rata terjual 3/minggu, lead time supplier 5 hari, stok 8 → pesan 1 dus (24 pcs)', $average);

        $category = RestockReason::for($this->forecastResult(['status' => 'insufficient_data', 'demand_class' => null, 'method' => 'CATEGORY', 'suggested_quantity' => 0]));
        $this->assertStringStartsWith('Pakai rata-rata kategori karena data belum cukup.', $category);
        $this->assertStringEndsWith('→ belum perlu pesan', $category);

        $none = RestockReason::for($this->forecastResult(['status' => 'insufficient_data', 'demand_class' => null, 'method' => null, 'forecast' => [], 'baseline' => [], 'weekly_rate' => null, 'suggested_quantity' => null]));
        $this->assertSame('Jumlah pesan belum bisa dihitung karena data belum cukup: belum ada penjualan untuk produk ini maupun kategorinya.', $none);
    }

    public function test_the_page_lists_what_to_order_with_the_reason_baseline_and_dated_run(): void
    {
        $run = $this->forecastRun('2026-11-09 02:00');
        $this->store($run, 'Gula Pasir 1 kg');
        $this->store($run, 'Kopi Bubuk', ['forecast' => [10, 12, 13, 11], 'suggested_quantity' => 48]);
        $this->store($run, 'Teh Celup', ['suggested_quantity' => 0, 'on_hand_snapshot' => 80]);
        $this->store($run, 'Garam', ['status' => 'insufficient_data', 'method' => 'AVG', 'weekly_rate' => 3.0]);

        $this->actingAs($this->owner)->get('/restock')->assertOk()
            ->assertSee('Saran dihitung Sen, 9 Nov 2026 02.00')
            ->assertSeeInOrder(['Perlu dipesan (3)', 'Garam', 'Gula Pasir 1 kg', 'pesan 1 dus (24 pcs)', 'Kopi Bubuk', 'pesan 2 dus (48 pcs)'])
            ->assertSee('Rata-rata terjual 12/minggu, lead time supplier 5 hari, stok 8 → pesan 1 dus (24 pcs)')
            // RST-7: one weekly figure when all 4 weeks match, each week otherwise. RST-2: the baseline is always shown.
            ->assertSee('Prakiraan 12/minggu')
            ->assertSee('Prakiraan per minggu: 10 · 12 · 13 · 11')
            ->assertSee('Rata-rata 4 minggu 11/minggu')
            ->assertSee('Metode SBA')
            ->assertSee('CV Maju Jaya')
            ->assertSee('Data belum cukup')
            ->assertSeeInOrder(['Tidak perlu pesan (1)', 'Teh Celup', 'belum perlu pesan']);
    }

    public function test_rows_where_no_order_is_possible_are_listed_apart(): void
    {
        $run = $this->forecastRun('2026-11-09 02:00');
        $this->store($run, 'Minyak Goreng', ['status' => 'missing_lead_time', 'suggested_quantity' => null, 'lead_time_snapshot' => null]);
        $this->store($run, 'Produk Baru', ['status' => 'insufficient_data', 'method' => null, 'forecast' => [], 'baseline' => [], 'weekly_rate' => null, 'suggested_quantity' => null]);

        $this->actingAs($this->owner)->get('/restock')->assertOk()
            ->assertSee('Belum bisa dihitung (2)')
            ->assertSee('Lead time kosong')
            ->assertSee('Lead time supplier belum diisi')
            ->assertSee('Rata-rata 4 minggu belum ada')
            ->assertSee('Tidak ada yang perlu dipesan saat ini.');
    }

    /** What the forecast service returns for a product without a supplier: no lead time, so no quantity. */
    public function test_products_without_a_supplier_stand_in_their_own_section_and_card(): void
    {
        $run = $this->forecastRun('2026-11-09 02:00');
        $noLeadTime = ['status' => 'missing_lead_time', 'suggested_quantity' => null, 'lead_time_snapshot' => null];
        $this->store($run, 'Garam', $noLeadTime)->product->update(['supplier_id' => null]);
        $this->store($run, 'Produk Baru', ['status' => 'insufficient_data', 'method' => null, 'forecast' => [], 'baseline' => [], 'weekly_rate' => null, 'suggested_quantity' => null])->product->update(['supplier_id' => null]);
        $this->store($run, 'Lama', $noLeadTime)->product->forceFill(['supplier_id' => null, 'deactivated_at' => now()])->save();
        $this->store($run, 'Minyak Goreng', $noLeadTime); // its supplier has no lead time yet
        $page = fn () => Livewire::actingAs($this->owner)->test(Restock::class);
        $names = fn (string $key) => $page()->viewData($key)->pluck('name')->all();

        // Also with nothing to order.
        $page()->assertSee('Tidak ada yang perlu dipesan saat ini.')
            ->assertSeeInOrder(['Belum punya supplier', '2 produk', 'Belum ada supplier', 'Garam', 'Belum ada supplier. Pilih supplier dulu supaya jumlah pesan bisa dihitung.', 'Produk Baru', 'Belum bisa dihitung (2)'])
            ->assertSeeHtml(route('products', ['edit' => Product::where('name', 'Garam')->value('id')]));
        $this->assertSame(['Garam', 'Produk Baru'], $names('orphans'));
        $this->assertSame(['Lama', 'Minyak Goreng'], $names('notPossible'));

        // And beside an order; the numbers of Beranda and the menu stay what can be ordered (D4).
        $this->store($run, 'Gula');
        $this->assertSame(['Garam', 'Produk Baru'], $names('orphans'));
        $this->assertSame(['Gula'], $names('toOrder'));
        $this->assertSame(1, RestockSummary::count());
    }

    // D14: per supplier, sold per day = weekly_rate / 7 and days left = floor(stock / that), on the stock the ledger
    // has after a voided and a returned sale.
    public function test_each_supplier_shows_cost_sold_per_day_and_days_left(): void
    {
        $run = $this->forecastRun('2026-11-09 02:00');
        $gula = $this->store($run, 'Gula', ['weekly_rate' => 14.0, 'suggested_quantity' => 24])->product;
        $gula->update(['cost_price' => 1000]);
        $this->store($run, 'Kopi', ['status' => 'insufficient_data', 'method' => 'AVG', 'weekly_rate' => 7.0, 'suggested_quantity' => 2]);
        $this->store($run, 'Minyak', ['suggested_quantity' => 3]);
        app(AdjustStock::class)->handle($gula, 10, 'Stok awal', $this->owner);
        $this->sell($this->owner, [[$gula->baseUnit(), 2]]);
        app(CorrectSale::class)->void($this->sell($this->owner, [[$gula->baseUnit(), 4]]), 'Salah ketik', $this->owner);
        $sale = $this->sell($this->owner, [[$gula->baseUnit(), 3]]);
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        // Stock 10 - 2 - 4 + 4 - 3 + 1 = 6, at 2 a day.
        Livewire::actingAs($this->owner)->test(Restock::class)
            ->assertViewHas('suppliers', function ($suppliers) {
                $rows = $suppliers->pluck('rows')->flatten(1)->keyBy('name');

                return [$rows['Gula']['stock'], $rows['Gula']['perDay'], $rows['Gula']['why'], $rows['Gula']['estimate']] === [6, '2,0', 'Habis ±3 hari lagi', 24000]
                    && $rows['Kopi']['why'] === 'Data belum cukup'
                    && $rows['Minyak']['why'] === 'Stok habis';
            })
            // Kopi and Minyak have no stock, Kopi with a day count the data does not support; only the empty two count.
            ->assertViewHas('soon', 2);
    }

    public function test_one_supplier_keeps_its_own_button_primary_and_two_add_create_all(): void
    {
        $run = $this->forecastRun('2026-11-09 02:00');
        $first = $this->store($run, 'Gula');
        $page = fn () => Livewire::actingAs($this->owner)->test(Restock::class);
        $primary = fn (string $html) => substr_count($html, 'tk-btn--primary');

        $html = $page()->assertDontSee('Buat semua pesanan')->assertSee('Buat pesanan')->html();
        $this->assertSame(1, $primary($html));

        $this->store($run, 'Kopi');
        $html = $page()->assertSee('Buat semua pesanan')->html();
        $this->assertSame(1, $primary($html));
    }

    public function test_a_failed_refresh_keeps_the_last_good_results_with_their_date(): void
    {
        $good = $this->forecastRun('2026-11-08 02:00');
        $this->store($good, 'Gula Pasir 1 kg');
        $this->forecastRun('2026-11-09 02:00', 'failed');

        $this->actingAs($this->owner)->get('/restock')->assertOk()
            ->assertSee('Saran dihitung Min, 8 Nov 2026 02.00')
            ->assertSee('Hitung ulang terakhir gagal (Sen, 9 Nov 2026 02.00). Yang tampil adalah hasil terakhir yang berhasil.')
            ->assertSee('Gula Pasir 1 kg');
    }

    public function test_empty_state_before_the_first_run(): void
    {
        $this->actingAs($this->owner)->get('/restock')->assertOk()
            ->assertSee('Belum ada saran belanja. Tekan Hitung ulang untuk membuat yang pertama.')
            ->assertSeeHtml('>Hitung ulang</span>');
    }

    public function test_hitung_ulang_queues_the_job_and_says_so(): void
    {
        Bus::fake();

        Livewire::actingAs($this->owner)->test(Restock::class)
            ->call('refreshForecasts')
            ->assertSee('Hitung ulang dimulai di latar belakang. Halaman ini memuat hasilnya setelah selesai.');

        Bus::assertDispatchedTimes(RefreshForecasts::class, 1);
    }

    public function test_a_kasir_cannot_refresh(): void
    {
        Bus::fake();
        $testable = Livewire::actingAs($this->owner)->test(Restock::class);
        $this->actingAs(User::factory()->kasir()->create());

        $testable->call('refreshForecasts')->assertForbidden();
        Bus::assertNotDispatched(RefreshForecasts::class);
    }

    public function test_a_stale_running_run_does_not_block_hitung_ulang_but_a_fresh_one_does(): void
    {
        $this->store($this->forecastRun('2026-11-08 02:00'), 'Gula Pasir 1 kg');
        $busy = 'Hitung ulang dimulai di latar belakang.';

        $run = ForecastRun::create(['status' => 'running', 'started_at' => now()->subSeconds(RefreshForecasts::TIMEOUT + 1)]);
        $this->actingAs($this->owner)->get('/restock')->assertOk()
            ->assertDontSee($busy)->assertDontSeeHtml('wire:poll')
            ->assertSee('Hitung ulang terakhir gagal');

        $run->update(['started_at' => now()->subSeconds(10)]);
        $this->actingAs($this->owner)->get('/restock')->assertOk()
            ->assertSee($busy)->assertSeeHtml('wire:poll')
            ->assertDontSee('Hitung ulang terakhir gagal');
    }
}

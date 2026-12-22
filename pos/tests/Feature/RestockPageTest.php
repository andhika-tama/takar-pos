<?php

namespace Tests\Feature;

use App\Jobs\RefreshForecasts;
use App\Livewire\Restock;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Support\RestockReason;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

/** RST-2, RST-4, RST-5, RST-6, RST-7, UNIT-4: the restock page reads the latest good run and says why. */
class RestockPageTest extends TestCase
{
    use RefreshDatabase;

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
            ->assertSeeInOrder(['Perlu dipesan (3)', 'Garam', 'Gula Pasir 1 kg', 'Pesan 1 dus (24 pcs)', 'Kopi Bubuk', 'Pesan 2 dus (48 pcs)'])
            ->assertSee('Rata-rata terjual 12/minggu, lead time supplier 5 hari, stok 8 → pesan 1 dus (24 pcs)')
            // RST-7: one weekly figure when all 4 weeks match, each week otherwise. RST-2: the baseline is always shown.
            ->assertSee('Perkiraan 12/minggu')
            ->assertSee('Perkiraan per minggu: 10 · 12 · 13 · 11')
            ->assertSee('Garis dasar 11/minggu')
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
            ->assertSee('Garis dasar belum ada')
            ->assertSee('Tidak ada yang perlu dipesan saat ini.');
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

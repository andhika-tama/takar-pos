<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Livewire\Reports\Omzet;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\SalesReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertSee(__('Estimate'))
            ->assertSee(__('Not tax advice.'))
            ->assertSee(__('Cumulative omzet is above Rp4.800.000.000. Check with a tax adviser whether you still qualify for PPh Final 0,5%.'));

        Livewire::actingAs($this->owner)->test(Omzet::class)
            ->set('year', 2025)->assertSee('Rp250.000')->assertDontSee('Rp4.800.000.001')
            ->assertDontSee(__('Cumulative omzet is above Rp4.800.000.000. Check with a tax adviser whether you still qualify for PPh Final 0,5%.'))
            ->set('year', 'abc')->assertOk()->assertSee('Rp4.800.000.001');
    }

    public function test_a_kasir_cannot_open_the_report_or_call_it(): void
    {
        $this->actingAs($this->kasir)->get('/reports/omzet')->assertForbidden();
        Livewire::actingAs($this->kasir)->test(Omzet::class)->assertForbidden();
    }
}

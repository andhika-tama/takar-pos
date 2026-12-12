<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\WeeklySales;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RST-1: weekly sales per product in base units, complete Monday weeks in the shop zone, voids out, returns netted. */
class WeeklySalesTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private Product $product;

    private ProductUnit $pcs;

    private ProductUnit $renceng;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->product = Product::factory()->create();
        $this->pcs = $this->product->baseUnit();
        $this->renceng = ProductUnit::factory()->for($this->product)->create(['name' => 'renceng', 'factor' => 10]);
        StockMovement::record($this->product, 10000, 'adjustment', $this->owner, 'Stok awal');
    }

    private function sellAt(string $at, array $lines, string $zone = 'Asia/Jakarta')
    {
        $this->travelTo(CarbonImmutable::parse($at, $zone));

        return $this->sell($this->owner, $lines);
    }

    private function series(string $asOf, string $zone = 'Asia/Jakarta'): array
    {
        return WeeklySales::forProduct($this->product, CarbonImmutable::parse($asOf, $zone));
    }

    public function test_series_is_in_base_units_dense_and_nets_voids_and_returns_against_the_sale_week(): void
    {
        // Week of 4 May: 2 pcs + 1 renceng = 12; a 5-pcs sale that is voided counts 0.
        $this->sellAt('2026-05-06 10:00', [[$this->pcs, 2], [$this->renceng, 1]]);
        $voided = $this->sellAt('2026-05-07 10:00', [[$this->pcs, 5]]);
        app(CorrectSale::class)->void($voided, 'Salah ketik', $this->owner);
        // Week of 11 May: nothing sold. Week of 18 May: 3 renceng, one returned in a later week -> 20.
        $returned = $this->sellAt('2026-05-20 10:00', [[$this->renceng, 3]]);
        // Review Focus 4: Sunday 23:59 shop time is still the week of 25 May; Monday 00:00 starts the next.
        $this->sellAt('2026-05-31 23:59', [[$this->pcs, 4]]);
        $this->sellAt('2026-06-01 00:00', [[$this->pcs, 7]]);
        $this->travelTo(CarbonImmutable::parse('2026-06-02 09:00', 'Asia/Jakarta'));
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items()->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $this->assertSame([12, 0, 20, 4, 7], $this->series('2026-06-10 12:00'));
        // The week of 1 June is not complete yet on 3 June, so it is left out.
        $this->assertSame([12, 0, 20, 4], $this->series('2026-06-03 12:00'));
        // At Monday 00:00 the week before has just completed.
        $this->assertSame([12, 0, 20, 4, 7], $this->series('2026-06-08 00:00'));
    }

    public function test_weeks_follow_the_shop_zone_not_the_app_zone(): void
    {
        ShopSetting::current()->update(['time_zone' => 'Asia/Makassar']);

        // 23:30 WIB on Sunday 31 May is 00:30 WITA on Monday 1 June: the shop's week of 1 June.
        $this->sellAt('2026-05-27 12:00', [[$this->pcs, 1]], 'Asia/Makassar');
        $this->sellAt('2026-05-31 23:30', [[$this->pcs, 3]], 'Asia/Jakarta');

        $this->assertSame([1, 3], $this->series('2026-06-08 08:00', 'Asia/Makassar'));
    }

    public function test_no_sales_or_only_this_weeks_sales_give_an_empty_series(): void
    {
        $this->assertSame([], $this->series('2026-06-10 12:00'));

        $this->sellAt('2026-06-09 10:00', [[$this->pcs, 2]]);
        $this->assertSame([], $this->series('2026-06-10 12:00'));
    }

    public function test_a_fully_voided_first_week_does_not_start_the_series(): void
    {
        $voided = $this->sellAt('2026-05-06 10:00', [[$this->pcs, 2]]);
        app(CorrectSale::class)->void($voided, 'Salah ketik', $this->owner);
        $this->sellAt('2026-05-20 10:00', [[$this->pcs, 1]]);

        $this->assertSame([1, 0], $this->series('2026-06-02 12:00'));
    }

    public function test_the_series_reaches_back_at_most_104_weeks(): void
    {
        $this->sellAt('2024-04-01 10:00', [[$this->pcs, 9]]); // 114 weeks before the week of 8 June 2026
        $this->sellAt('2026-06-01 10:00', [[$this->pcs, 2]]);

        $series = $this->series('2026-06-10 12:00');

        $this->assertCount(104, $series);
        $this->assertSame(2, end($series));
        $this->assertSame(2, array_sum($series));
    }

    public function test_other_products_do_not_leak_in(): void
    {
        $other = Product::factory()->create();
        StockMovement::record($other, 100, 'adjustment', $this->owner, 'Stok awal');
        $this->sellAt('2026-05-06 10:00', [[$other->baseUnit(), 5], [$this->pcs, 1]]);

        $this->assertSame([1], $this->series('2026-05-13 12:00'));
    }
}

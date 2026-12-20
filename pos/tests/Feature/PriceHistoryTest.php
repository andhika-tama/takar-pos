<?php

namespace Tests\Feature;

use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Support\PriceHistory;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** OFF-9: the price and active-state of a unit at a past instant. */
class PriceHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function change(ProductUnit $unit, int $price, CarbonImmutable $at): PriceChange
    {
        return PriceChange::factory()->create(['product_unit_id' => $unit->id, 'sell_price' => $price, 'effective_at' => $at]);
    }

    public function test_price_before_at_and_after_a_change(): void
    {
        $unit = Product::factory()->create()->baseUnit();
        $t0 = CarbonImmutable::parse('2020-03-01 10:00:00.123456');
        $t1 = $t0->addDay();
        $this->change($unit, 3000, $t0);
        $this->change($unit, 3500, $t1);

        $this->assertNull(PriceHistory::at($unit->id, $t0->subMicrosecond()));
        $this->assertSame(3000, PriceHistory::at($unit->id, $t0)->sell_price);
        $this->assertSame(3000, PriceHistory::at($unit->id, $t1->subMicrosecond())->sell_price);
        $this->assertSame(3500, PriceHistory::at($unit->id, $t1)->sell_price);
        $this->assertSame(3500, PriceHistory::at($unit->id, $t1->addDay())->sell_price);
    }

    public function test_units_of_one_product_keep_separate_histories(): void
    {
        $product = Product::factory()->create();
        $pcs = $product->baseUnit();
        $dus = ProductUnit::factory()->for($product)->create();
        $t = CarbonImmutable::parse('2020-03-01 10:00:00');
        $this->change($pcs, 3000, $t);
        $this->change($dus, 70000, $t->addHour());

        $this->assertSame(3000, PriceHistory::at($pcs->id, $t->addDay())->sell_price);
        $this->assertSame(70000, PriceHistory::at($dus->id, $t->addDay())->sell_price);
        $this->assertNull(PriceHistory::at($dus->id, $t));
    }

    public function test_same_instant_tie_goes_to_the_later_id(): void
    {
        $unit = Product::factory()->create()->baseUnit();
        $t = CarbonImmutable::parse('2020-03-01 10:00:00.5');
        $this->change($unit, 1000, $t);
        $this->change($unit, 2000, $t);

        $this->assertSame(2000, PriceHistory::at($unit->id, $t)->sell_price);
    }

    public function test_product_deactivated_after_t_was_active_at_t(): void
    {
        $t = CarbonImmutable::parse('2020-03-01 10:00:00');
        $product = Product::factory()->create(['deactivated_at' => $t->addDay()]);

        $this->assertTrue(PriceHistory::wasActiveAt($product->id, $t));
        $this->assertFalse(PriceHistory::wasActiveAt($product->id, $t->addDay()));
        $this->assertFalse(PriceHistory::wasActiveAt($product->id, $t->addDays(2)));
        $this->assertTrue(PriceHistory::wasActiveAt(Product::factory()->create()->id, $t));
        $this->assertFalse(PriceHistory::wasActiveAt(999999, $t));
    }

    public function test_unit_deactivated_after_t_was_active_at_t(): void
    {
        $t = CarbonImmutable::parse('2020-03-01 10:00:00');
        $unit = ProductUnit::factory()->create(['deactivated_at' => $t->addDay()]);

        $this->assertTrue(PriceHistory::unitWasActiveAt($unit->id, $t));
        $this->assertFalse(PriceHistory::unitWasActiveAt($unit->id, $t->addDays(2)));
        $this->assertTrue(PriceHistory::unitWasActiveAt(ProductUnit::factory()->create()->id, $t));
        $this->assertFalse(PriceHistory::unitWasActiveAt(999999, $t));
    }
}

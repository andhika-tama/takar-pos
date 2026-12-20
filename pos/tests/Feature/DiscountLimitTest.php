<?php

namespace Tests\Feature;

use App\Exceptions\CheckoutRejected;
use App\Livewire\Settings;
use App\Models\DiscountLimitChange;
use App\Models\Product;
use App\Models\Promo;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\DiscountLimit;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** PROMO-7, plan D9: the Owner's maximum manual discount, kept as history and checked at the sale time. */
class DiscountLimitTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create();
        $this->product = Product::factory()->create();
        $this->product->baseUnit()->update(['sell_price' => 10000]);
        StockMovement::record($this->product, 100, 'adjustment', $this->owner, 'Stok awal');
    }

    private function rejected(callable $checkout): CheckoutRejected
    {
        try {
            $checkout();
        } catch (CheckoutRejected $e) {
            return $e;
        }

        $this->fail('The checkout was accepted.');
    }

    private function setLimit(int $bp, string $at = 'now'): void
    {
        DiscountLimitChange::create(['limit_bp' => $bp, 'effective_at' => CarbonImmutable::parse($at, 'Asia/Jakarta'), 'created_by' => $this->owner->id]);
    }

    public function test_the_limit_defaults_to_100_percent_and_at_picks_the_value_in_force(): void
    {
        $this->assertSame(10000, DiscountLimit::at(now()));

        $this->setLimit(2000, '2026-12-10 08:00');
        $this->setLimit(500, '2026-12-12 08:00');

        $at = fn (string $t) => DiscountLimit::at(CarbonImmutable::parse($t, 'Asia/Jakarta'));
        $this->assertSame(10000, $at('2026-12-09 12:00')); // before any change
        $this->assertSame(2000, $at('2026-12-11 12:00'));
        $this->assertSame(500, $at('2026-12-12 08:00'));
        $this->assertSame(500, DiscountLimit::at(now()));
    }

    public function test_a_kasir_discount_above_the_limit_is_refused_measured_against_its_base(): void
    {
        $this->setLimit(1000);
        $unit = $this->product->baseUnit();

        $over = [
            [[[$unit, 2, ['type' => 'percent', 'value' => 1001]]], []],
            [[[$unit, 2, ['type' => 'nominal', 'value' => 2001]]], []], // 10% of 20000
            [[[$unit, 1]], ['transaction_discount' => ['type' => 'percent', 'value' => 1001]]],
            [[[$unit, 1, ['type' => 'nominal', 'value' => 1000]]], ['transaction_discount' => ['type' => 'nominal', 'value' => 901]]], // 10% of 9000
        ];
        foreach ($over as [$lines, $request]) {
            $this->assertSame(CheckoutRejected::DISCOUNT_LIMIT, $this->rejected(fn () => $this->sell($this->kasir, $lines, $request))->reason);
        }
        $this->assertSame(0, Sale::count());

        $this->sell($this->kasir, [[$unit, 2, ['type' => 'nominal', 'value' => 2000]]]); // exactly the limit passes
        $this->assertSame(1, Sale::count());
    }

    public function test_the_owner_and_promo_lines_are_exempt(): void
    {
        $this->setLimit(0);
        $unit = $this->product->baseUnit();

        $this->sell($this->owner, [[$unit, 1, ['type' => 'percent', 'value' => 5000]]], ['transaction_discount' => ['type' => 'percent', 'value' => 5000]]);

        Promo::factory()->create(['discount_type' => 'percent', 'discount_value' => 1000, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()])
            ->products()->attach($this->product);
        $sale = $this->sell($this->kasir, [[$unit, 1]]);

        $this->assertSame(9000, $sale->grand_total); // a Kasir sells a promo line at limit 0
    }

    public function test_a_sale_is_checked_against_the_limit_at_its_sale_time(): void
    {
        $this->setLimit(500, '2026-12-13 09:00');
        $this->setLimit(5000, '2026-12-13 11:00'); // takes effect after "now"
        $unit = $this->product->baseUnit();

        $this->assertSame(CheckoutRejected::DISCOUNT_LIMIT, $this->rejected(fn () => $this->sell($this->kasir, [[$unit, 1, ['type' => 'percent', 'value' => 1000]]]))->reason);

        $this->travelTo(CarbonImmutable::parse('2026-12-13 11:30', 'Asia/Jakarta'));
        $this->sell($this->kasir, [[$unit, 1, ['type' => 'percent', 'value' => 1000]]]);
        $this->assertSame(1, Sale::count());
    }

    public function test_the_owner_changes_the_limit_and_each_change_is_kept(): void
    {
        $this->actingAs($this->owner);
        $before = DiscountLimitChange::count();

        Livewire::test(Settings::class)->assertSet('max_manual_discount', '100')
            ->set('max_manual_discount', '12,5')->call('save')->assertHasNoErrors();
        $change = DiscountLimitChange::latest('id')->first();
        $this->assertSame([$before + 1, 1250, $this->owner->id], [DiscountLimitChange::count(), $change->limit_bp, $change->created_by]);
        $this->assertTrue($change->effective_at->eq(now()));
        $this->assertSame(1250, DiscountLimit::at(now()));

        Livewire::test(Settings::class)->assertSet('max_manual_discount', '12,5')->call('save'); // unchanged: no new row
        $this->assertSame($before + 1, DiscountLimitChange::count());

        Livewire::test(Settings::class)->set('max_manual_discount', '101')->call('save')->assertHasErrors('max_manual_discount');
        $this->assertSame($before + 1, DiscountLimitChange::count());
    }

    public function test_a_failed_history_row_rolls_back_the_settings_change(): void
    {
        $this->actingAs($this->owner);
        DiscountLimitChange::creating(fn () => throw new \RuntimeException('boom'));

        try {
            Livewire::test(Settings::class)->set('business_name', 'Toko Baru')->set('max_manual_discount', '12,5')->call('save');
        } catch (\RuntimeException) {
        }

        $this->assertNotSame('Toko Baru', ShopSetting::current()->business_name);
    }

    public function test_a_kasir_cannot_change_the_limit(): void
    {
        $this->actingAs($this->kasir);

        Livewire::test(Settings::class)->assertForbidden();
        $this->assertSame(10000, DiscountLimit::at(now()));
    }
}

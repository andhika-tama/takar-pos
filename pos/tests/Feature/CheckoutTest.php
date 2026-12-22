<?php

namespace Tests\Feature;

use App\Actions\Checkout;
use App\Actions\CheckoutRequest;
use App\Exceptions\CheckoutRejected;
use App\Livewire\Products;
use App\Models\DiscountLimitChange;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** SELL-3..SELL-7, SELL-9, UNIT-2, UNIT-6, PROMO-7: the atomic, idempotent checkout action. */
class CheckoutTest extends TestCase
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

    public function test_insufficient_stock_on_any_line_records_nothing(): void
    {
        $kopi = $this->stocked(5, 3000);
        $gula = $this->stocked(1, 15000);

        $rejection = $this->rejected(fn () => $this->sell($this->kasir, [[$kopi->baseUnit(), 2], [$gula->baseUnit(), 2]]));

        $this->assertSame(CheckoutRejected::STOCK, $rejection->reason);
        $this->assertSame(36000, $rejection->cart->grandTotal); // the server's cart, for the till to show
        $this->assertNothingSold();
        $this->assertSame([5, 1], [$kopi->refresh()->stock_on_hand, $gula->refresh()->stock_on_hand]);
        $this->assertSame(2, StockMovement::count()); // only the opening stock
    }

    public function test_the_same_key_twice_returns_the_first_sale(): void
    {
        $unit = $this->stocked(10, 5000)->baseUnit();
        $key = (string) Str::uuid();

        $first = $this->sell($this->kasir, [[$unit, 2]], ['checkout_key' => $key]);
        // A retry replays the first sale even when its cart differs.
        $again = $this->sell($this->kasir, [[$unit, 5]], ['checkout_key' => $key]);

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertTrue($again->is($first));
        $this->assertSame(1, Sale::count());
        $this->assertSame(8, $unit->product->refresh()->stock_on_hand);
        $this->assertSame(1, StockMovement::where('type', 'sale')->count());
    }

    public function test_one_renceng_of_10_plus_3_pcs_takes_13_and_is_refused_when_only_12_remain(): void
    {
        $enough = $this->stocked(13, 1000);
        $renceng = ProductUnit::factory()->for($enough)->create(['name' => 'renceng', 'factor' => 10, 'sell_price' => 9000]);

        $sale = $this->sell($this->kasir, [[$renceng, 1], [$enough->baseUnit(), 3]]);

        $this->assertSame(0, $enough->refresh()->stock_on_hand);
        $movement = StockMovement::where('type', 'sale')->sole();
        $this->assertSame([-13, $enough->id, Sale::class, $sale->id, $this->kasir->id],
            [$movement->quantity, $movement->product_id, $movement->source_type, $movement->source_id, $movement->user_id]);
        $this->assertSame([[1, 10], [3, 3]], $sale->items()->orderBy('id')->get()->map(fn ($i) => [$i->quantity, $i->base_quantity])->all());

        $short = $this->stocked(12, 1000);
        $rencengShort = ProductUnit::factory()->for($short)->create(['name' => 'renceng', 'factor' => 10, 'sell_price' => 9000]);

        $rejection = $this->rejected(fn () => $this->sell($this->kasir, [[$rencengShort, 1], [$short->baseUnit(), 3]]));

        $this->assertSame(CheckoutRejected::STOCK, $rejection->reason);
        $this->assertSame(12, $short->refresh()->stock_on_hand);
        $this->assertSame(1, Sale::count());
    }

    public function test_sale_lines_keep_unit_name_factor_price_cost_and_promo_after_later_edits(): void
    {
        $product = $this->stocked(50, 1000, ['name' => 'Kopi Kapal Api', 'cost_price' => 900]);
        $renceng = ProductUnit::factory()->for($product)->create(['name' => 'renceng', 'factor' => 10, 'sell_price' => 9500]);

        $sale = $this->sell($this->kasir, [[$renceng, 2]]);

        $renceng->update(['name' => 'pak', 'factor' => 12, 'sell_price' => 12000]);
        $product->update(['name' => 'Kopi Baru', 'cost_price' => 1100]);

        $item = $sale->items()->sole();
        $this->assertSame(
            [$product->id, $renceng->id, 'Kopi Kapal Api', 'renceng', 10, 2, 20, 9500, 'normal', 900, null, null],
            [$item->product_id, $item->product_unit_id, $item->product_name, $item->unit_name, $item->unit_factor, $item->quantity,
                $item->base_quantity, $item->unit_price, $item->price_source, $item->unit_cost, $item->promo_id, $item->promo_name],
        );
    }

    public function test_totals_discounts_tax_and_payment_are_stored(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);
        $a = $this->stocked(10, 10000)->baseUnit();
        $b = $this->stocked(10, 5000)->baseUnit();

        $sale = $this->sell($this->kasir, [
            [$a, 2, ['type' => 'percent', 'value' => 1000]],
            [$b, 1, ['type' => 'nominal', 'value' => 500]],
        ], [
            'transaction_discount' => ['type' => 'nominal', 'value' => 1000],
            'payment' => ['method' => 'tunai', 'paid' => 25000],
        ])->refresh();

        // 20000 + 5000, item discounts 2000 + 500, transaction 1000 (800 + 200), tax 11% of 21500.
        $this->assertSame([25000, 2500, 'nominal', 1000, 1000, 21500, 1100, 2365, 23865], [
            $sale->gross_total, $sale->item_discount_total, $sale->transaction_discount_type, $sale->transaction_discount_value,
            $sale->transaction_discount_amount, $sale->net_total, $sale->tax_rate_bp, $sale->tax_amount, $sale->grand_total,
        ]);
        $this->assertSame([
            ['percent', 1000, 2000, 800, 17200, 1892],
            ['nominal', 500, 500, 200, 4300, 473],
        ], $sale->items()->orderBy('id')->get()->map(fn ($i) => [
            $i->manual_discount_type, $i->manual_discount_value, $i->item_discount, $i->transaction_discount_share, $i->net_total, $i->tax_share,
        ])->all());

        $this->assertSame(['tunai', 25000, 1135, false, null], [
            $sale->payment->method, $sale->payment->amount_tendered, $sale->payment->change_amount, $sale->payment->qris_confirmed, $sale->payment->qris_reference,
        ]);

        $this->assertSame('TRX-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT), $sale->number);
        $this->assertSame($this->kasir->id, $sale->cashier_id);
        $this->assertNull($sale->device_id);
        $this->assertNull($sale->device_sold_at);
        $this->assertFalse($sale->clock_flagged);
        $this->assertNotNull($sale->sold_at);
        $this->assertTrue($sale->sold_at->equalTo($sale->received_at));

        $qris = $this->sell($this->kasir, [[$b, 1]], ['payment' => ['method' => 'qris', 'confirmed' => true, 'reference' => 'QR-1234']]);
        $this->assertSame(['qris', 5550, 0, true, 'QR-1234'], [
            $qris->payment->method, $qris->payment->amount_tendered, $qris->payment->change_amount, $qris->payment->qris_confirmed, $qris->payment->qris_reference,
        ]);
    }

    public function test_a_kasir_manual_discount_above_the_limit_is_refused_and_the_owner_is_exempt(): void
    {
        DiscountLimitChange::create(['limit_bp' => 1000, 'effective_at' => now()]);
        $unit = $this->stocked(100, 10000)->baseUnit();

        $over = [
            [[[$unit, 1, ['type' => 'percent', 'value' => 1001]]], []],
            [[[$unit, 1, ['type' => 'nominal', 'value' => 1001]]], []],
            [[[$unit, 1]], ['transaction_discount' => ['type' => 'percent', 'value' => 1001]]],
            // The transaction base is after item discounts: 10% of 9000 is 900.
            [[[$unit, 1, ['type' => 'nominal', 'value' => 1000]]], ['transaction_discount' => ['type' => 'nominal', 'value' => 901]]],
        ];
        foreach ($over as [$lines, $request]) {
            $this->assertSame(CheckoutRejected::DISCOUNT_LIMIT, $this->rejected(fn () => $this->sell($this->kasir, $lines, $request))->reason);
        }
        $this->assertNothingSold();

        $this->sell($this->kasir, [[$unit, 1, ['type' => 'percent', 'value' => 1000]]]);
        $this->sell($this->kasir, [[$unit, 1, ['type' => 'nominal', 'value' => 1000]]], ['transaction_discount' => ['type' => 'nominal', 'value' => 900]]);
        $this->sell($this->owner, [[$unit, 1, ['type' => 'percent', 'value' => 5000]]], ['transaction_discount' => ['type' => 'percent', 'value' => 5000]]);

        $this->assertSame(3, Sale::count());
    }

    public function test_a_changed_price_is_refused_with_the_server_cart(): void
    {
        $unit = $this->stocked(10, 5000)->baseUnit();
        ProductUnit::find($unit->id)->update(['sell_price' => 6000]);

        $rejection = $this->rejected(fn () => $this->sell($this->kasir, [[$unit, 2]])); // the till still shows 5000

        $this->assertSame(CheckoutRejected::PRICE_MISMATCH, $rejection->reason);
        $this->assertSame(12000, $rejection->cart->grandTotal);
        $this->assertSame(12000, $rejection->cart->lines[0]['net_total']);
        $this->assertNothingSold();
        $this->assertSame(10, $unit->product->refresh()->stock_on_hand);
    }

    public function test_a_discount_larger_than_its_line_is_refused(): void
    {
        $unit = $this->stocked(10, 5000)->baseUnit();

        $rejection = $this->rejected(fn () => app(Checkout::class)->handle(CheckoutRequest::fromArray([
            'checkout_key' => (string) Str::uuid(),
            'lines' => [['product_unit_id' => $unit->id, 'quantity' => 1, 'manual_discount' => ['type' => 'nominal', 'value' => 6000]]],
            'payment' => ['method' => 'tunai', 'paid' => 0],
            'client_total' => 0,
        ]), $this->owner));

        $this->assertSame(CheckoutRejected::INVALID_DISCOUNT, $rejection->reason);
        $this->assertNothingSold();
    }

    public function test_an_inactive_or_unknown_product_or_unit_is_refused(): void
    {
        $product = $this->stocked(10, 5000);
        $dus = ProductUnit::factory()->for($product)->create(['factor' => 5, 'deactivated_at' => now()]);
        $inactive = $this->stocked(10, 5000);
        $inactive->forceFill(['deactivated_at' => now()])->save();
        $unknown = new ProductUnit(['sell_price' => 5000, 'factor' => 1]);
        $unknown->id = 999999;

        foreach ([$dus, $inactive->baseUnit(), $unknown] as $unit) {
            $rejection = $this->rejected(fn () => $this->sell($this->kasir, [[$product->baseUnit(), 1], [$unit, 1]]));
            $this->assertSame(CheckoutRejected::INACTIVE, $rejection->reason);
        }

        $this->assertNothingSold();
    }

    public function test_a_product_with_a_sale_reads_nonaktifkan_and_is_deactivated_not_deleted(): void
    {
        $product = $this->stocked(5, 3000, ['name' => 'Kopi Kapal Api']);
        $this->sell($this->kasir, [[$product->baseUnit(), 1]]);
        $this->assertTrue($product->saleItems()->exists());
        $this->assertTrue($product->hasHistory());

        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('edit', $product->id)
            ->assertSeeText(__('Deactivate'))
            ->assertDontSeeText(__('Delete'))
            ->call('confirmRemove', $product->id)
            ->call('remove', $product->id);

        $this->assertNotNull($product->refresh()->deactivated_at);
    }

    /** A product whose base unit sells at $price, with $stock on hand through the ledger. */
    private function stocked(int $stock, int $price, array $attributes = []): Product
    {
        $product = Product::factory()->create($attributes);
        $product->baseUnit()->update(['sell_price' => $price]);
        StockMovement::record($product, $stock, 'adjustment', $this->owner, 'Stok awal');

        return $product;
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

    private function assertNothingSold(): void
    {
        $this->assertSame([0, 0, 0, 0], [Sale::count(), SaleItem::count(), Payment::count(), StockMovement::where('type', 'sale')->count()]);
    }
}

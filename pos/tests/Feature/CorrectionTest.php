<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** COR-1..COR-3, ACC-6: voids and returns sit beside a sale, refund half-up and put stock back. */
class CorrectionTest extends TestCase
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

    public function test_kasir_is_refused_and_nothing_is_written(): void
    {
        [$product, $sale] = $this->soldPieces(3, 500);

        $this->expectException(AuthorizationException::class);
        try {
            app(CorrectSale::class)->void($sale, 'Salah ketik', $this->kasir);
        } finally {
            $this->assertSame(0, $sale->corrections()->count());
            $this->assertSame(7, $product->refresh()->stock_on_hand);
        }
    }

    public function test_reason_is_required(): void
    {
        [, $sale] = $this->soldPieces(3, 500);

        $this->expectException(ValidationException::class);
        app(CorrectSale::class)->void($sale, '  ', $this->owner);
    }

    public function test_void_refunds_the_whole_sale_restores_stock_and_is_audited(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);
        [$product, $sale] = $this->soldPieces(3, 500);

        $correction = app(CorrectSale::class)->void($sale, 'Salah ketik', $this->owner);

        $this->assertSame('void', $correction->type);
        $this->assertSame($sale->grand_total, $correction->refund_total);
        $this->assertTrue($sale->isVoided());
        $this->assertSame(10, $product->refresh()->stock_on_hand);
        $this->assertSame(10, (int) StockMovement::where('product_id', $product->id)->sum('quantity'));
        $this->assertDatabaseHas('stock_movements', ['product_id' => $product->id, 'type' => 'return', 'quantity' => 3, 'source_id' => $correction->id]);
        $audit = DB::table('audit_entries')->where('action', 'sale.voided')->first();
        $this->assertSame($correction->id, $audit->subject_id);
        $this->assertStringContainsString('Salah ketik', $audit->after);
    }

    public function test_void_is_refused_twice_and_after_a_return(): void
    {
        [, $sale] = $this->soldPieces(3, 500);
        $line = $sale->items()->first();
        $other = $this->soldPieces(3, 500)[1];
        app(CorrectSale::class)->return($other, [['sale_item_id' => $other->items()->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $this->assertRefused(fn () => app(CorrectSale::class)->void($other, 'Batal', $this->owner));

        app(CorrectSale::class)->void($sale, 'Batal', $this->owner);
        $this->assertRefused(fn () => app(CorrectSale::class)->void($sale, 'Batal lagi', $this->owner));
        $this->assertRefused(fn () => app(CorrectSale::class)->return($sale, [['sale_item_id' => $line->id, 'quantity' => 1]], 'Rusak', $this->owner));
    }

    public function test_returning_more_than_remains_is_refused(): void
    {
        [$product, $sale] = $this->soldPieces(3, 500);
        $id = $sale->items()->first()->id;
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $id, 'quantity' => 2]], 'Rusak', $this->owner);

        $this->assertRefused(fn () => app(CorrectSale::class)->return($sale, [['sale_item_id' => $id, 'quantity' => 2]], 'Rusak', $this->owner));
        $this->assertRefused(fn () => app(CorrectSale::class)->return($sale, [['sale_item_id' => $id, 'quantity' => 0]], 'Rusak', $this->owner));
        $this->assertRefused(fn () => app(CorrectSale::class)->return($sale, [['sale_item_id' => $id, 'quantity' => 1], ['sale_item_id' => $id, 'quantity' => 1]], 'Rusak', $this->owner));
        $this->assertSame(1, $sale->corrections()->count());
        $this->assertSame(9, $product->refresh()->stock_on_hand);
    }

    public function test_refunds_are_half_up_and_the_final_return_takes_the_remainder(): void
    {
        [$product, $sale] = $this->soldPieces(3, 500); // 3 x 500 less 500 = net 1000
        $id = $sale->items()->first()->id;
        $this->assertSame(1000, $sale->items()->first()->net_total);

        $refunds = [];
        foreach ([1, 1, 1] as $quantity) {
            $refunds[] = app(CorrectSale::class)->return($sale, [['sale_item_id' => $id, 'quantity' => $quantity]], 'Rusak', $this->owner)->refund_total;
        }

        $this->assertSame([333, 334, 333], $refunds);
        $this->assertSame(10, $product->refresh()->stock_on_hand);
    }

    public function test_tax_is_refunded_with_the_same_remainder_rule_and_dus_returns_base_units(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);
        $product = Product::factory()->create();
        StockMovement::record($product, 100, 'adjustment', $this->owner, 'Stok awal');
        $dus = ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 100_001]);
        $sale = $this->sell($this->kasir, [[$dus, 3]]);
        $line = $sale->items()->first();
        $this->assertSame(24 * 3, $line->base_quantity);

        $c1 = app(CorrectSale::class)->return($sale, [['sale_item_id' => $line->id, 'quantity' => 2]], 'Rusak', $this->owner);
        $c2 = app(CorrectSale::class)->return($sale, [['sale_item_id' => $line->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $this->assertSame($line->net_total + $line->tax_share, $c1->refund_total + $c2->refund_total);
        $this->assertSame(48, $c1->items()->first()->base_quantity);
        $this->assertSame(100 - 72 + 72, $product->refresh()->stock_on_hand);
        $this->assertSame($product->stock_on_hand, (int) StockMovement::where('product_id', $product->id)->sum('quantity'));
    }

    public function test_half_up_is_not_floor_net_1001_over_two_units_refunds_501_then_500(): void
    {
        $sale = $this->soldWith(2, 1001, 1001);
        $id = $sale->items()->first()->id;

        $amounts = [];
        foreach ([1, 1] as $quantity) {
            $amounts[] = app(CorrectSale::class)->return($sale, [['sale_item_id' => $id, 'quantity' => $quantity]], 'Rusak', $this->owner)->items()->first()->net_amount;
        }

        $this->assertSame([501, 500], $amounts);
    }

    public function test_returning_one_unit_at_a_time_never_overshoots_and_the_last_unit_can_be_returned(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);
        $sale = $this->soldWith(10, 136, 1224); // net 136, tax 11% = 15 (14.96)
        $line = $sale->items()->first();
        $this->assertSame([136, 15], [$line->net_total, $line->tax_share]);

        $nets = $taxes = [];
        for ($i = 0; $i < 10; $i++) {
            $item = app(CorrectSale::class)->return($sale, [['sale_item_id' => $line->id, 'quantity' => 1]], 'Rusak', $this->owner)->items()->first();
            $nets[] = $item->net_amount;
            $taxes[] = $item->tax_amount;
        }

        $this->assertSame([14, 13, 14, 13, 14, 14, 13, 14, 13, 14], $nets);
        $this->assertSame([2, 1, 2, 1, 2, 1, 2, 1, 2, 1], $taxes);
        $this->assertSame([136, 15], [array_sum($nets), array_sum($taxes)]);
    }

    public function test_stock_is_put_back_in_ascending_product_id_order(): void
    {
        $low = Product::factory()->create();
        $high = Product::factory()->create();
        foreach ([$low, $high] as $p) {
            $p->baseUnit()->update(['sell_price' => 1000]);
            StockMovement::record($p, 5, 'adjustment', $this->owner, 'Stok awal');
        }
        // Lines in descending product order; the stock writes must still go ascending (plan D4).
        $sale = $this->sell($this->kasir, [[$high->baseUnit()->refresh(), 1], [$low->baseUnit()->refresh(), 1]]);

        $touched = [];
        DB::listen(function ($q) use (&$touched) {
            if (str_starts_with($q->sql, 'UPDATE products SET stock_on_hand')) {
                $touched[] = $q->bindings[1];
            }
        });
        app(CorrectSale::class)->void($sale, 'Salah', $this->owner);

        $this->assertSame([$low->id, $high->id], $touched);
    }

    private function soldWith(int $quantity, int $price, int $discount): Sale
    {
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => $price]);
        StockMovement::record($product, 20, 'adjustment', $this->owner, 'Stok awal');

        return $this->sell($this->kasir, [[$product->baseUnit()->refresh(), $quantity, ['type' => 'nominal', 'value' => $discount]]]);
    }

    private function soldPieces(int $quantity, int $price): array
    {
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => $price]);
        StockMovement::record($product, 10, 'adjustment', $this->owner, 'Stok awal');

        // A nominal 500 discount makes net 3 x 500 - 500 = 1000 for three pieces.
        return [$product, $this->sell($this->kasir, [[$product->baseUnit()->refresh(), $quantity, ['type' => 'nominal', 'value' => 500]]])];
    }

    private function assertRefused(callable $correct): void
    {
        try {
            $correct();
            $this->fail('The correction was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }
}

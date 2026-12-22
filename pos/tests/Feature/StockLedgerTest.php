<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\ReceiveStock;
use App\Livewire\Products;
use App\Livewire\Stock\Adjustments;
use App\Livewire\Stock\Movements;
use App\Livewire\Stock\Receipts;
use App\Livewire\Suppliers;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseReceipt;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Constraints\SeeInOrder;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** STK-1..STK-5, UNIT-2, UNIT-5: the stock ledger, purchase receipts and adjustments. */
class StockLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->supplier = Supplier::factory()->create();
        $this->actingAs($this->owner);
    }

    public function test_receiving_2_dus_of_24_raises_stock_by_48_and_lowers_on_order_not_below_zero(): void
    {
        [$gula, $gulaDus] = $this->productWithDus(24, onOrder: 100);
        [$kopi, $kopiDus] = $this->productWithDus(24, onOrder: 30);

        $receipt = $this->receive([
            ['product_unit_id' => $gulaDus->id, 'quantity' => 2, 'unit_cost' => 100_000],
            ['product_unit_id' => $kopiDus->id, 'quantity' => 2, 'unit_cost' => 100_000],
        ]);

        $this->assertSame([48, 52], [$gula->refresh()->stock_on_hand, $gula->on_order]);
        $this->assertSame([48, 0], [$kopi->refresh()->stock_on_hand, $kopi->on_order]);

        $movement = StockMovement::where('product_id', $gula->id)->sole();
        $this->assertSame(
            [48, 'purchase', PurchaseReceipt::class, $receipt->id, $this->owner->id],
            [$movement->quantity, $movement->type, $movement->source_type, $movement->source_id, $movement->user_id],
        );
        $this->assertSame($this->supplier->id, $receipt->supplier_id);
        $this->assertSame([[$gulaDus->id, 2, 100_000, 24], [$kopiDus->id, 2, 100_000, 24]],
            $receipt->items()->orderBy('id')->get()->map(fn ($item) => [$item->product_unit_id, $item->quantity, $item->unit_cost, $item->unit_factor])->all());
    }

    public function test_a_supplier_with_receipts_is_not_deleted(): void
    {
        [, $dus] = $this->productWithDus(24); // no product names this supplier
        $this->receive([['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => 100_000]]);

        Livewire::test(Suppliers::class)
            ->assertDontSeeHtml('confirmDelete('.$this->supplier->id.')')
            ->call('delete', $this->supplier->id)
            ->assertHasErrors('delete');

        $this->assertModelExists($this->supplier);
    }

    public function test_the_unit_cost_becomes_the_base_cost_rounded_half_up(): void
    {
        [$product, $dus] = $this->productWithDus(24);

        $this->receive([['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => 100_000]]);

        $this->assertSame(4167, $product->refresh()->cost_price); // 100000 / 24 = 4166.67

        $this->receive([['product_unit_id' => $product->baseUnit()->id, 'quantity' => 3, 'unit_cost' => 4100]]);

        $this->assertSame(4100, $product->refresh()->cost_price);
        $this->assertSame(27, $product->stock_on_hand);
    }

    public function test_two_lines_for_one_product_apply_in_order_and_the_last_cost_wins(): void
    {
        [$product, $dus] = $this->productWithDus(10);

        $this->receive([
            ['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => 50_000],
            ['product_unit_id' => $product->baseUnit()->id, 'quantity' => 4, 'unit_cost' => 4_800],
        ]);

        $this->assertSame([14, 4800], [$product->refresh()->stock_on_hand, $product->cost_price]);
        $this->assertSame([10, 4], StockMovement::orderBy('id')->pluck('quantity')->all());
    }

    public function test_a_deactivated_product_or_unit_is_not_received(): void
    {
        [$product, $dus] = $this->productWithDus(24);
        $dus->forceFill(['deactivated_at' => now()])->save();
        $other = Product::factory()->create(['deactivated_at' => now()]);

        foreach ([$dus->id, $other->baseUnit()->id] as $unitId) {
            try {
                $this->receive([
                    ['product_unit_id' => $product->baseUnit()->id, 'quantity' => 1, 'unit_cost' => 1000],
                    ['product_unit_id' => $unitId, 'quantity' => 1, 'unit_cost' => 1000],
                ]);
                $this->fail('An inactive unit was received.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('lines.1.product_unit_id', $e->errors());
            }
        }

        $this->assertSame(0, StockMovement::count());
        $this->assertSame(0, PurchaseReceipt::count());
        $this->assertSame(0, $product->refresh()->stock_on_hand);
    }

    public function test_an_adjustment_moves_stock_and_is_audited(): void
    {
        $product = Product::factory()->create();

        $movement = app(AdjustStock::class)->handle($product, 12, '  Stok awal  ', $this->owner);

        $this->assertSame(12, $product->refresh()->stock_on_hand);
        $this->assertSame([12, 'adjustment', 'Stok awal', $this->owner->id, $product->id],
            [$movement->quantity, $movement->type, $movement->reason, $movement->user_id, $movement->product_id]);

        $entry = DB::table('audit_entries')->where('action', 'stock.adjusted')->sole();
        $this->assertSame(['stock.adjusted', StockMovement::class, $movement->id, $this->owner->id],
            [$entry->action, $entry->subject_type, $entry->subject_id, $entry->user_id]);
        $this->assertEquals(['product_id' => $product->id, 'delta' => 12, 'reason' => 'Stok awal', 'stock_on_hand' => 12],
            json_decode($entry->after, true));

        app(AdjustStock::class)->handle($product, -5, 'Rusak', $this->owner);
        $this->assertSame(7, $product->refresh()->stock_on_hand);
    }

    public function test_an_adjustment_needs_a_reason_and_a_non_zero_quantity(): void
    {
        $product = Product::factory()->create();

        foreach ([[5, '   ', 'reason'], [0, 'Rusak', 'quantity']] as [$delta, $reason, $field]) {
            try {
                app(AdjustStock::class)->handle($product, $delta, $reason, $this->owner);
                $this->fail('The adjustment was accepted.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }

        $this->assertSame(0, StockMovement::count());
    }

    public function test_an_adjustment_cannot_make_stock_negative(): void
    {
        $product = Product::factory()->create();
        app(AdjustStock::class)->handle($product, 5, 'Stok awal', $this->owner);

        try {
            app(AdjustStock::class)->handle($product, -6, 'Rusak', $this->owner);
            $this->fail('Stock went below zero.');
        } catch (ValidationException $e) {
            // The database CHECK refused it; the error reads as a form message.
            $this->assertSame([__('Stock cannot go below zero. On hand is :count.', ['count' => 5])], $e->errors()['quantity']);
        }

        $this->assertSame(5, $product->refresh()->stock_on_hand);
        $this->assertSame(1, StockMovement::count());
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'stock.adjusted')->count());
    }

    public function test_stock_verify_passes_on_clean_data_and_fails_on_a_broken_balance(): void
    {
        [$product, $dus] = $this->productWithDus(24);
        $untouched = Product::factory()->create(['name' => 'Teh Celup']);
        $this->receive([['product_unit_id' => $dus->id, 'quantity' => 2, 'unit_cost' => 100_000]]);
        app(AdjustStock::class)->handle($product, -3, 'Rusak', $this->owner);

        $this->artisan('stock:verify')->assertExitCode(0);

        DB::table('products')->where('id', $untouched->id)->update(['stock_on_hand' => 7]);

        $this->artisan('stock:verify')->expectsOutputToContain('Teh Celup')->assertExitCode(1);
    }

    public function test_the_receipts_screen_records_a_receipt(): void
    {
        [$product, $dus] = $this->productWithDus(24);

        Livewire::test(Receipts::class)
            ->call('create')
            ->set('supplier_id', $this->supplier->id)
            ->set('lines.0.product_unit_id', $dus->id)
            ->set('lines.0.quantity', '2')
            ->set('lines.0.unit_cost', '100000')
            ->call('addLine')
            ->set('lines.1.product_unit_id', $product->baseUnit()->id)
            ->set('lines.1.quantity', '0')
            ->set('lines.1.unit_cost', '-1')
            ->call('save')
            ->assertHasErrors(['lines.1.quantity' => 'min', 'lines.1.unit_cost' => 'min'])
            ->call('removeLine', 1)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showForm', false)
            ->assertSee(rupiah(200_000));

        $this->assertSame([48, 4167], [$product->refresh()->stock_on_hand, $product->cost_price]);
        $this->assertSame(0, DB::table('audit_entries')->where('action', 'like', 'stock%')->count()); // receipts are not audited
    }

    public function test_the_adjustments_screen_adds_and_removes_stock_and_explains_a_refusal(): void
    {
        $product = Product::factory()->create();

        Livewire::test(Adjustments::class)
            ->call('create')
            ->set('product_id', $product->id)
            ->set('direction', 'add')
            ->set('quantity', '4')
            ->call('save')
            ->assertHasErrors(['reason' => 'required'])
            ->set('reason', 'Stok awal')
            ->call('save')
            ->assertHasNoErrors()
            ->call('create')
            ->set('product_id', $product->id)
            ->set('direction', 'remove')
            ->set('quantity', '9')
            ->set('reason', 'Rusak')
            ->call('save')
            ->assertHasErrors('quantity')
            ->assertSee(__('Stock cannot go below zero. On hand is :count.', ['count' => 4]))
            ->set('quantity', '1')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(3, $product->refresh()->stock_on_hand);
        $this->assertSame([4, -1], StockMovement::orderBy('id')->pluck('quantity')->all());
    }

    public function test_the_movements_screen_shows_a_products_history_newest_first(): void
    {
        $product = Product::factory()->create();
        app(AdjustStock::class)->handle($product, 10, 'Stok awal', $this->owner);
        app(AdjustStock::class)->handle($product, -2, 'Kemasan sobek', $this->owner);

        $html = Livewire::test(Movements::class)->set('product_id', $product->id)->html();

        $after = fn (int $count) => __('After: :count', ['count' => $count]);
        $this->assertThat(['−2', $after(8), 'Kemasan sobek', '+10', $after(10), 'Stok awal'], new SeeInOrder($html));
        $this->assertStringContainsString(e($this->owner->name), $html);
    }

    public function test_the_movements_screen_pages_and_keeps_the_on_hand_after_each_row(): void
    {
        $product = Product::factory()->create();
        foreach (range(1, 21) as $n) {
            app(AdjustStock::class)->handle($product, $n, "Masuk $n", $this->owner);
        }

        Livewire::test(Movements::class)
            ->set('product_id', $product->id)
            ->assertSee(__('Page :page of :last', ['page' => 1, 'last' => 2]))
            ->assertDontSee('Masuk 1<', false)
            ->call('nextPage')
            ->assertSee('Masuk 1<', false)
            ->assertSee(__('After: :count', ['count' => 1]))
            ->assertDontSee('Masuk 2<', false);
    }

    public function test_the_low_stock_badge_shows_at_the_threshold_and_not_above(): void
    {
        $product = Product::factory()->create(['low_stock_threshold' => 5]);
        app(AdjustStock::class)->handle($product, 5, 'Stok awal', $this->owner);

        Livewire::test(Products::class)->assertSee(__('Running low').' · 5 ');
        Livewire::test(Movements::class)->set('product_id', $product->id)->assertSee(__('Low stock'));

        app(AdjustStock::class)->handle($product, 1, 'Ketemu di gudang', $this->owner);

        Livewire::test(Products::class)->assertDontSee(__('Running low').' · 6 ');
        Livewire::test(Movements::class)->set('product_id', $product->id)->assertDontSee(__('Low stock'));
    }

    public function test_a_product_with_a_movement_reads_nonaktifkan_and_is_kept(): void
    {
        $product = Product::factory()->create(['name' => 'Kopi Kapal Api']);
        app(AdjustStock::class)->handle($product, 1, 'Stok awal', $this->owner);
        $this->assertTrue($product->hasHistory());

        Livewire::test(Products::class)
            ->call('edit', $product->id)
            ->assertSeeText(__('Deactivate'))
            ->assertDontSeeText(__('Delete'))
            ->call('confirmRemove', $product->id)
            ->assertSee(__('Deactivate :name?', ['name' => 'Kopi Kapal Api']))
            ->call('remove', $product->id);

        $this->assertNotNull($product->refresh()->deactivated_at);
    }

    public function test_the_products_list_query_count_does_not_grow_with_products(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(Products::class);

            return count(DB::getQueryLog());
        };

        Product::factory()->create();
        $one = $count();
        Product::factory()->count(3)->create();

        $this->assertSame($one, $count());
    }

    /** @return array{Product, ProductUnit} */
    private function productWithDus(int $factor, int $onOrder = 0): array
    {
        $product = Product::factory()->create();
        $product->forceFill(['on_order' => $onOrder])->save();

        return [$product, ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => $factor])];
    }

    private function receive(array $lines): PurchaseReceipt
    {
        return app(ReceiveStock::class)->handle($this->supplier, $lines, $this->owner);
    }
}

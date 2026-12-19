<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\ReceiveStock;
use App\Livewire\Dashboard;
use App\Livewire\Stock\Receipts;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\Supplier;
use App\Models\User;
use App\Support\MarginGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** MRG-1: the margin guard warns, suggests, and never changes a price. */
class MarginGuardTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->supplier = Supplier::factory()->create();
        ShopSetting::current()->update(['min_margin_bp' => 1000]);
    }

    /** @return array{Product, ProductUnit} base cost 4167, pcs at 5500, dus of 24 at 105000 */
    private function product(): array
    {
        $product = Product::factory()->create(['cost_price' => 4167]);
        $product->baseUnit()->update(['sell_price' => 5500]);

        return [$product, ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 105000])];
    }

    public function test_a_dus_below_the_minimum_is_flagged_with_a_suggestion_rounded_up_to_rp100(): void
    {
        [$product] = $this->product();

        $this->assertSame([['unit' => 'dus', 'margin_bp' => 475, 'suggested_price' => 111200]], MarginGuard::check($product->load('units')));
    }

    public function test_a_unit_at_or_above_the_minimum_is_not_flagged_and_inactive_units_are_skipped(): void
    {
        [$product, $dus] = $this->product();
        $dus->update(['sell_price' => 111200]);
        $this->assertSame([], MarginGuard::check($product->load('units')));

        $dus->update(['sell_price' => 100000]);
        $dus->forceFill(['deactivated_at' => now()])->save();
        $this->assertSame([], MarginGuard::check($product->load('units')));
    }

    public function test_a_zero_price_and_a_100_percent_minimum_do_not_divide_by_zero(): void
    {
        [$product, $dus] = $this->product();
        $dus->update(['sell_price' => 0]);
        ShopSetting::current()->update(['min_margin_bp' => 10000]);

        $flagged = MarginGuard::check($product->load('units'));

        $this->assertSame(['pcs'], array_column($flagged, 'unit'));
        $this->assertGreaterThan(0, $flagged[0]['suggested_price']);
    }

    public function test_receiving_shows_the_warning_and_changes_no_price(): void
    {
        [$product, $dus] = $this->product();
        $product->forceFill(['cost_price' => 1000])->save();
        $prices = PriceChange::count();

        Livewire::actingAs($this->owner)->test(Receipts::class)->call('create')
            ->set('supplier_id', $this->supplier->id)
            ->set('lines', [['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => 100008]])
            ->call('save')
            ->assertSee('Margin rendah')->assertSee('Rp111.200')->assertSee('4,7%');

        $this->assertSame(105000, $dus->fresh()->sell_price);
        $this->assertSame(5500, $product->baseUnit()->sell_price);
        $this->assertSame($prices, PriceChange::count());
    }

    public function test_a_healthy_receipt_shows_no_warning(): void
    {
        [$product, $dus] = $this->product();

        Livewire::actingAs($this->owner)->test(Receipts::class)->call('create')
            ->set('supplier_id', $this->supplier->id)
            ->set('lines', [['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => 60000]])
            ->call('save')->assertDontSee('Margin rendah');
    }

    public function test_the_dashboard_top_products_flag_low_margin_products(): void
    {
        [$product, $dus] = $this->product();
        $this->stock($product, 100);
        $this->sell($this->owner, [[$dus, 1]]);

        Livewire::actingAs($this->owner)->test(Dashboard::class)->assertSee('Margin rendah');

        $product->forceFill(['cost_price' => 1000])->save();
        Livewire::actingAs($this->owner)->test(Dashboard::class)->assertDontSee('Margin rendah');
    }

    public function test_receive_stock_rejects_bad_lines_inside_the_action(): void
    {
        [, $dus] = $this->product();
        $bad = [
            'no lines' => [],
            'zero quantity' => [['product_unit_id' => $dus->id, 'quantity' => 0, 'unit_cost' => 1000]],
            'negative cost' => [['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => -1]],
        ];

        foreach ($bad as $name => $lines) {
            try {
                app(ReceiveStock::class)->handle($this->supplier, $lines, $this->owner);
                $this->fail("$name was accepted");
            } catch (ValidationException) {
                $this->assertSame(0, Product::where('stock_on_hand', '>', 0)->count(), $name);
            }
        }
    }

    public function test_receive_stock_rejects_a_unit_deactivated_after_the_check(): void
    {
        [, $dus] = $this->product();
        $dus->forceFill(['deactivated_at' => now()])->save();

        $this->expectException(ValidationException::class);
        app(ReceiveStock::class)->handle($this->supplier, [['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => 1000]], $this->owner);
    }

    private function stock(Product $product, int $quantity): void
    {
        app(AdjustStock::class)->handle($product, $quantity, 'Stok awal', $this->owner);
    }
}

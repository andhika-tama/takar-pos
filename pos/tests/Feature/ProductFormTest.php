<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\CorrectSale;
use App\Actions\ReceiveStock;
use App\Livewire\Products;
use App\Livewire\Stock\Receipts;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** REDESIGN.md 7.5, D11: the product form as a page of its own, with its summary and margin warnings. */
class ProductFormTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private Product $gula;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->actingAs($this->owner);
        ShopSetting::current()->update(['min_margin_bp' => 800]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Jakarta'));
        $this->gula = Product::factory()->create(['name' => 'Gula', 'cost_price' => 1000, 'low_stock_threshold' => 2]);
        $this->gula->baseUnit()->update(['sell_price' => 2000]);
    }

    private function form(): Testable
    {
        return Livewire::test(Products::class)->call('edit', $this->gula->id);
    }

    public function test_the_summary_shows_stock_weekly_sales_value_and_the_last_receipt(): void
    {
        $summary = $this->form()->viewData('summary');
        $this->assertSame([0, 0, 0, null], [$summary['stock'], $summary['weekly'], $summary['value'], $summary['receivedAt']]);

        $supplier = Supplier::factory()->create();
        $line = [['product_unit_id' => $this->gula->baseUnit()->id, 'quantity' => 20, 'unit_cost' => 1000]];
        app(ReceiveStock::class)->handle($supplier, $line, $this->owner);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00', 'Asia/Jakarta'));
        app(ReceiveStock::class)->handle($supplier, $line, $this->owner);
        app(CorrectSale::class)->void($this->sell($this->owner, [[$this->gula->baseUnit(), 9]]), 'Salah input', $this->owner);
        $sale = $this->sell($this->owner, [[$this->gula->baseUnit(), 6]]);
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items->sole()->id, 'quantity' => 2]], 'Rusak', $this->owner);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00', 'Asia/Jakarta'));
        // Another product's receipt is not this one's.
        $other = Product::factory()->create();
        app(ReceiveStock::class)->handle($supplier, [['product_unit_id' => $other->baseUnit()->id, 'quantity' => 1, 'unit_cost' => 5]], $this->owner);

        $summary = $this->form()->viewData('summary');

        // 40 received, 6 sold, 2 returned: 36 pcs; net 4 sold over 4 weeks.
        $this->assertSame([36, 1, 36_000], [$summary['stock'], $summary['weekly'], $summary['value']]);
        $this->assertSame('12 Des', $summary['receivedAt']);
    }

    public function test_the_price_history_holds_the_base_units_last_five_changes(): void
    {
        $unit = $this->gula->baseUnit();
        ProductUnit::factory()->for($this->gula)->create(['factor' => 10, 'sell_price' => 19000]);
        foreach ([2100, 2200, 2300, 2400] as $price) {
            $this->travel(1)->days();
            $unit->update(['sell_price' => $price]);
        }
        $this->travel(1)->days();
        $unit->update(['tiers' => [['min_qty' => 5, 'unit_price' => 2200]]]);

        $prices = $this->form()->viewData('summary')['prices'];

        $this->assertSame([2400, 2400, 2300, 2200, 2100], array_column($prices, 'price'));
        $this->assertSame([2400, 2300, 2200, 2100, 2000], array_column($prices, 'previous'));
        $this->assertSame('6 Des 2026', $prices[0]['date']);
        $this->form()->assertSee(__('Grosir prices changed'))->assertDontSee(__('First price'));

        $new = Product::factory()->create();
        $prices = Livewire::test(Products::class)->call('edit', $new->id)->viewData('summary')['prices'];
        $this->assertSame([null], array_column($prices, 'previous'));
    }

    public function test_a_unit_below_the_minimum_margin_warns_with_the_lowest_safe_price(): void
    {
        $this->form()->assertDontSee('jual pcs minimal')
            ->call('addUnit')->set('units.1.name', 'dus')->set('units.1.factor', '10')->set('units.1.sell_price', '10500')
            ->assertSee('dus: margin 4,7%')
            ->assertSee('di bawah minimum toko 8%')
            ->assertSee('Rp10.900')
            ->assertSee('Rp10.000') // the dus cost is the base cost times 10, and not an input
            ->assertDontSeeHtml('units.1.cost')
            ->set('units.1.sell_price', '10900')->assertDontSee('dus: margin');

        // A grosir price under the minimum is marked on its row.
        $this->form()->call('addTier', 0)->set('units.0.tiers.0.min_qty', '5')->set('units.0.tiers.0.unit_price', '1050')
            ->assertSee('< 8%')
            ->set('units.0.tiers.0.unit_price', '1500')->assertDontSee('< 8%');

        // Half-typed values show no margin instead of breaking the page.
        $this->form()->set('cost_price', 'abc')->set('units.0.sell_price', '')->assertOk()->assertDontSee('minimum toko');
    }

    public function test_the_form_replaces_the_list_takes_scans_in_the_focused_field_and_offers_the_right_action(): void
    {
        $page = $this->form()
            ->assertDontSeeHtml('role="dialog"')
            ->assertDontSeeHtml('wire:click="edit(')
            ->assertSeeHtml('x-data="productPicker"')
            ->assertSeeHtml('data-scan="fill"')
            ->assertSeeHtml('wire:click="confirmRemove('.$this->gula->id.')"')
            ->assertSeeText(__('Delete'));

        // A scan outside a barcode field changes nothing while the form is open.
        $page->call('scanned', '123')->assertSet('search', '')->assertHasNoErrors();

        app(AdjustStock::class)->handle($this->gula, 1, 'Stok awal', $this->owner);
        $this->form()->assertSeeHtml('role="switch"')->assertSeeText(__('Deactivate'))
            ->set('name', 'Gula Halus')
            ->call('confirmRemove', $this->gula->id)
            ->call('cancel') // "Kembali" in the confirmation keeps the form and its edits
            ->assertSet('showForm', true)->assertSet('name', 'Gula Halus')
            ->call('cancel')
            ->assertSet('showForm', false);
    }

    public function test_the_goods_received_margin_warning_links_to_that_products_form(): void
    {
        Livewire::test(Receipts::class)
            ->set('supplier_id', Supplier::factory()->create()->id)
            ->set('lines', [['product_unit_id' => $this->gula->baseUnit()->id, 'quantity' => 1, 'unit_cost' => 1999]])
            ->call('save')
            ->assertSeeHtml('href="'.route('products', ['edit' => $this->gula->id]).'"');
    }
}

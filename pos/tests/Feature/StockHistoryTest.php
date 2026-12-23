<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\CorrectSale;
use App\Actions\ReceiveStock;
use App\Livewire\Stock\Movements;
use App\Livewire\StockCount as StockCountPage;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleCorrection;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** REDESIGN.md 7.5, D12: the stock history's 30 days and type filter; the stok opname's progress and stepper. */
class StockHistoryTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->actingAs($this->owner);
    }

    /** 100 in, long ago; then 40 in, 5 and 3 sold, the 3 voided, 2 of the 5 returned, 4 adjusted away. */
    private function history(): Product
    {
        $product = Product::factory()->create(['cost_price' => 500]);
        $dus = ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => 40]);

        $this->travelTo(now()->subDays(31));
        app(AdjustStock::class)->handle($product, 100, 'Stok awal', $this->owner);
        $this->travelBack();

        app(ReceiveStock::class)->handle(Supplier::factory()->create(), [['product_unit_id' => $dus->id, 'quantity' => 1, 'unit_cost' => 20000]], $this->owner);
        $returned = $this->sell($this->owner, [[$product->baseUnit(), 5]]);
        $voided = $this->sell($this->owner, [[$product->baseUnit(), 3]]);
        app(CorrectSale::class)->void($voided, 'Salah', $this->owner);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items()->first()->id, 'quantity' => 2]], 'Rusak', $this->owner);
        app(AdjustStock::class)->handle($product->refresh(), -4, 'Rusak', $this->owner);

        return $product->refresh();
    }

    public function test_the_last_30_days_add_up_what_came_in_and_went_out(): void
    {
        $product = $this->history();

        Livewire::test(Movements::class)->set('product_id', $product->id)
            ->assertViewHas('in', 45) // 40 received, 3 back from the void, 2 returned
            ->assertViewHas('out', 12); // 5 and 3 sold, 4 adjusted
    }

    public function test_the_type_filter_keeps_the_true_on_hand_after_each_row(): void
    {
        $product = $this->history();
        $rows = fn (string $type) => Livewire::test(Movements::class)->set('product_id', $product->id)->set('type', $type)
            ->viewData('movements')->getCollection()->map(fn ($m) => [$m->quantity, (int) $m->stock_after])->all();

        $this->assertSame([[-4, 133], [-3, 132], [-5, 135]], array_values(array_filter($rows(''), fn ($row) => $row[0] < 0)));
        $this->assertSame([[2, 137], [3, 135]], $rows('return'));
        $this->assertSame([[40, 140]], $rows('purchase'));
        $this->assertCount(7, $rows('bogus'));
    }

    /** RiwayatStok, "Keterangan": the reason when there is one, else the sale's number or the supplier. */
    public function test_each_movement_says_where_it_comes_from(): void
    {
        $product = $this->history();
        $supplier = Supplier::sole();
        [$returned, $voided] = Sale::orderBy('id')->get()->all();
        // A gap has no reason of its own; it belongs to the offline sale that was short.
        StockMovement::record($product, 1, 'sync_gap', $this->owner, null, $voided);
        StockMovement::record($product, 1, 'return', $this->owner, null, SaleCorrection::where('sale_id', $returned->id)->sole());

        $page = Livewire::test(Movements::class)->set('product_id', $product->id)->assertSee('Keterangan')->assertDontSee('Alasan');
        $this->assertSame(
            [$returned->number, $voided->number, 'Rusak', 'Rusak', 'Salah', $voided->number, $returned->number, $supplier->name, 'Stok awal'],
            $page->viewData('movements')->getCollection()->map(fn (StockMovement $m) => $m->origin())->all(),
        );
        $page->assertSeeInOrder([$returned->number, $supplier->name, 'Stok awal']);
    }

    public function test_a_later_page_of_a_type_keeps_the_true_on_hand_after_each_row(): void
    {
        $product = Product::factory()->create();
        app(AdjustStock::class)->handle($product, 100, 'Stok awal', $this->owner);
        foreach (range(1, 22) as $i) {
            $this->sell($this->owner, [[$product->baseUnit(), 1]]);
            app(AdjustStock::class)->handle($product->refresh(), 3, 'Bonus', $this->owner); // hidden by the filter, but counted
        }

        $rows = Livewire::withQueryParams(['product' => $product->id, 'type' => 'sale', 'page' => 2])->test(Movements::class)->viewData('movements');

        // The two oldest sales: 100 - 1 + 3 - 1, and 100 - 1.
        $this->assertSame([101, 99], $rows->getCollection()->map(fn ($m) => (int) $m->stock_after)->all());
    }

    public function test_a_product_deactivated_during_the_count_stays_in_the_total(): void
    {
        [$teh] = [Product::factory()->create(['name' => 'Teh']), Product::factory()->create(['name' => 'Air'])];
        StockCount::create(['status' => 'open', 'started_by' => $this->owner->id]);

        $page = Livewire::test(StockCountPage::class)->call('setCount', $teh->id, '4');
        $teh->forceFill(['deactivated_at' => now()])->save();

        $page->call('cancel')->assertViewHas('total', 2)->assertViewHas('capped', false);
    }

    public function test_the_count_says_when_it_lists_only_the_first_uncounted_products(): void
    {
        Product::factory()->count(31)->create();
        StockCount::create(['status' => 'open', 'started_by' => $this->owner->id]);

        Livewire::test(StockCountPage::class)
            ->assertViewHas('found', fn ($found) => $found->count() === 30)
            ->assertViewHas('capped', true)
            ->assertSee(__('Only the first matches are listed; type more to narrow.'));
    }

    public function test_the_count_shows_its_progress_and_the_stepper_never_goes_below_zero(): void
    {
        $drinks = Category::factory()->create();
        $teh = Product::factory()->for($drinks)->create(['name' => 'Teh']);
        Product::factory()->for($drinks)->create(['name' => 'Air']);
        Product::factory()->for($drinks)->create(['name' => 'Lama'])->forceFill(['deactivated_at' => now()])->save();
        Product::factory()->create(['name' => 'Sabun']);
        $count = StockCount::create(['category_id' => $drinks->id, 'status' => 'open', 'started_by' => $this->owner->id]);
        $counted = fn () => $count->lines()->value('counted');

        $page = Livewire::test(StockCountPage::class)->assertViewHas('total', 2)
            ->call('step', $teh->id, -1);
        $this->assertSame(0, $counted());
        $page->call('step', $teh->id, 1)->call('step', $teh->id, 1);
        $this->assertSame(2, $counted());
        // The uncounted products of this count are listed below the counted ones.
        $page->assertViewHas('found', fn ($found) => $found->pluck('name')->all() === ['Air'])
            ->assertSee(__('Finish count · :count differences', ['count' => 1]));
    }
}

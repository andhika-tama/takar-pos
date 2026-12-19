<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\FinishCount;
use App\Actions\RecordCount;
use App\Livewire\StockCount as StockCountPage;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** OPN-1 to OPN-3, D24: stok opname by scan. */
class StockCountTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
    }

    private function product(int $stock, ?Category $category = null, array $attributes = []): Product
    {
        $product = Product::factory()->create(array_filter(['category_id' => $category?->id]) + $attributes);
        if ($stock > 0) {
            app(AdjustStock::class)->handle($product, $stock, 'Stok awal', $this->owner);
        }

        return $product->refresh();
    }

    private function openCount(?Category $category = null): StockCount
    {
        return StockCount::create(['category_id' => $category?->id, 'status' => 'open', 'started_by' => $this->owner->id]);
    }

    private function opnameMovements(Product $product)
    {
        return StockMovement::where('product_id', $product->id)->where('reason', 'like', 'Stok opname #%')->get();
    }

    public function test_a_scan_of_a_dus_barcode_adds_its_factor_to_the_count(): void
    {
        $product = $this->product(30);
        ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => 24, 'barcode' => '8990024']);
        $count = $this->openCount();

        $page = Livewire::actingAs($this->owner)->test(StockCountPage::class)->call('scanned', '8990024');
        $this->assertSame(24, $count->lines()->where('product_id', $product->id)->value('counted'));

        $page->call('scanned', '8990024');
        $this->assertSame(48, $count->lines()->where('product_id', $product->id)->value('counted'));
    }

    public function test_an_unknown_barcode_is_refused_and_counts_nothing(): void
    {
        $count = $this->openCount();

        Livewire::actingAs($this->owner)->test(StockCountPage::class)->call('scanned', '000')->assertHasErrors('search');
        $this->assertSame(0, $count->lines()->count());
    }

    public function test_a_category_count_refuses_products_of_other_categories(): void
    {
        $drinks = Category::factory()->create();
        $in = $this->product(5, $drinks);
        $out = $this->product(5);
        $count = $this->openCount($drinks);

        app(RecordCount::class)->handle($count, $in, 4);
        $this->assertSame(1, $count->lines()->count());

        $this->expectException(ValidationException::class);
        app(RecordCount::class)->handle($count, $out, 4);
    }

    public function test_typing_a_count_sets_it_and_stores_the_current_stock(): void
    {
        $product = $this->product(22);
        $count = $this->openCount();

        Livewire::actingAs($this->owner)->test(StockCountPage::class)->call('setCount', $product->id, '20');

        $line = $count->lines()->first();
        $this->assertSame([20, 22], [$line->counted, $line->recorded_on_hand]);
        $this->assertNotNull($line->counted_at);
    }

    public function test_changing_a_count_refreshes_the_recorded_stock(): void
    {
        $product = $this->product(22);
        $count = $this->openCount();
        app(RecordCount::class)->handle($count, $product, 20);

        app(AdjustStock::class)->handle($product, -2, 'Sale', $this->owner);
        app(RecordCount::class)->handle($count, $product, 19);

        $this->assertSame(20, $count->lines()->first()->recorded_on_hand);
    }

    public function test_finishing_writes_one_adjustment_per_difference_and_leaves_the_rest(): void
    {
        [$a, $b, $c, $uncounted] = [$this->product(10), $this->product(10), $this->product(10), $this->product(7)];
        $count = $this->openCount();
        $record = app(RecordCount::class);
        $record->handle($count, $a, 8);
        $record->handle($count, $b, 13);
        $record->handle($count, $c, 10);

        app(FinishCount::class)->handle($count, $this->owner);

        $this->assertSame([-2], $this->opnameMovements($a)->pluck('quantity')->all());
        $this->assertSame([3], $this->opnameMovements($b)->pluck('quantity')->all());
        $this->assertCount(0, $this->opnameMovements($c));
        $this->assertCount(0, $this->opnameMovements($uncounted));
        $this->assertSame([8, 13, 10, 7], [$a->refresh()->stock_on_hand, $b->refresh()->stock_on_hand, $c->refresh()->stock_on_hand, $uncounted->refresh()->stock_on_hand]);
        $this->assertSame('Stok opname #'.$count->id, $this->opnameMovements($a)->first()->reason);
        $this->assertSame('finished', $count->refresh()->status);
        $this->assertNotNull($count->finished_at);
    }

    public function test_a_sale_between_counting_and_finishing_is_not_double_counted(): void
    {
        $product = $this->product(22);
        $count = $this->openCount();
        app(RecordCount::class)->handle($count, $product, 20); // recorded 22, counted 20

        StockMovement::record($product, -2, 'sale', $this->owner); // stock 20 now

        app(FinishCount::class)->handle($count, $this->owner);

        // delta = 20 - 22 = -2 applied to 20 -> 18: the sale and the loss are both kept.
        $this->assertSame(18, $product->refresh()->stock_on_hand);
        $this->assertSame([-2], $this->opnameMovements($product)->pluck('quantity')->all());
    }

    public function test_a_delta_that_would_go_below_zero_is_clamped_and_reported(): void
    {
        $product = $this->product(5);
        $count = $this->openCount();
        app(RecordCount::class)->handle($count, $product, 0); // recorded 5, counted 0 -> delta -5

        StockMovement::record($product, -3, 'sale', $this->owner); // 2 left

        $result = app(FinishCount::class)->handle($count, $this->owner);

        $this->assertSame(0, $product->refresh()->stock_on_hand);
        $this->assertSame([-2], $this->opnameMovements($product)->pluck('quantity')->all());
        $this->assertSame([['product_id' => $product->id, 'name' => $product->name, 'wanted' => -5, 'applied' => -2]], $result['clamped']);
    }

    public function test_a_finished_count_is_read_only(): void
    {
        $product = $this->product(5);
        $count = $this->openCount();
        app(RecordCount::class)->handle($count, $product, 5);
        app(FinishCount::class)->handle($count, $this->owner);

        foreach ([
            fn () => app(RecordCount::class)->handle($count->refresh(), $product, 1),
            fn () => app(FinishCount::class)->handle($count->refresh(), $this->owner),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A finished count accepted a change.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_cancel_writes_nothing(): void
    {
        $product = $this->product(10);
        $count = $this->openCount();
        app(RecordCount::class)->handle($count, $product, 3);
        $before = StockMovement::count();

        Livewire::actingAs($this->owner)->test(StockCountPage::class)->call('discard');

        $this->assertSame('cancelled', $count->refresh()->status);
        $this->assertSame([$before, 10], [StockMovement::count(), $product->refresh()->stock_on_hand]);
    }

    public function test_discard_leaves_a_count_another_tab_finished_meanwhile(): void
    {
        $product = $this->product(10);
        $count = $this->openCount();
        app(RecordCount::class)->handle($count, $product, 7);
        $page = Livewire::actingAs($this->owner)->test(StockCountPage::class);

        // The other tab finishes the count right after this request has read it as open.
        $finished = false;
        StockCount::retrieved(function (StockCount $read) use (&$finished) {
            if (! $finished && $read->status === 'open') {
                $finished = true;
                app(FinishCount::class)->handle($read, $this->owner);
            }
        });

        $page->call('discard')->assertHasErrors(['count' => __('This count is closed.')]);

        $this->assertSame('finished', $count->refresh()->status);
        $this->assertSame([-3], $this->opnameMovements($product)->pluck('quantity')->all());
    }

    public function test_only_one_count_is_open_at_a_time_and_it_can_be_continued(): void
    {
        $product = $this->product(10);
        $page = Livewire::actingAs($this->owner)->test(StockCountPage::class)->call('start', null);
        $page->call('setCount', $product->id, '4');

        Livewire::actingAs($this->owner)->test(StockCountPage::class)->assertSee($product->name)->call('start', null);
        $this->assertSame(1, StockCount::where('status', 'open')->count());
    }

    public function test_a_kasir_is_refused(): void
    {
        $kasir = User::factory()->kasir()->create();
        $this->actingAs($kasir)->get('/stock/counts')->assertForbidden();
        Livewire::actingAs($kasir)->test(StockCountPage::class)->assertForbidden();
    }
}

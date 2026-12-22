<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\CorrectSale;
use App\Actions\CreateSupplierOrders;
use App\Actions\MarkOrderOrdered;
use App\Actions\ReceiveStock;
use App\Livewire\Products;
use App\Livewire\Restock;
use App\Livewire\SupplierOrders;
use App\Livewire\Suppliers;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** ORD-1, ORD-3, UNIT-4: supplier orders from restock advice. */
class SupplierOrderTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private ForecastRun $run;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->run = ForecastRun::create(['status' => 'succeeded', 'started_at' => now()->subMinute(), 'finished_at' => now()]);
    }

    /** A product with a dus (factor 24) as its purchase unit, and a latest suggestion in base units. */
    private function suggested(?Supplier $supplier, int $suggested, int $factor = 24, string $name = 'Produk'): Product
    {
        $product = Product::factory()->create(['name' => $name, 'supplier_id' => $supplier?->id]);
        if ($factor > 1) {
            $unit = ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => $factor]);
            $product->forceFill(['purchase_unit_id' => $unit->id])->save();
        }
        $result = new ForecastResult([
            'status' => 'ok', 'demand_class' => 'smooth', 'method' => 'SBA',
            'forecast' => [1, 1, 1, 1], 'baseline' => [1, 1, 1, 1], 'suggested_quantity' => $suggested, 'on_hand_snapshot' => 0,
            'on_order_snapshot' => 0, 'pack_size_snapshot' => $factor, 'purchase_unit_name' => $factor > 1 ? 'dus' : 'pcs', 'base_unit_name' => 'pcs',
        ]);
        $result->forecast_run_id = $this->run->id;
        $result->product_id = $product->id;
        $result->save();

        return $product;
    }

    private function create(array $products): Collection
    {
        return app(CreateSupplierOrders::class)->handle(array_map(fn (Product $p) => $p->id, $products), $this->owner);
    }

    public function test_six_products_across_two_suppliers_make_two_drafts(): void
    {
        $a = Supplier::factory()->create();
        $b = Supplier::factory()->create();
        $products = [
            $this->suggested($a, 48), $this->suggested($a, 24), $this->suggested($a, 10),
            $this->suggested($b, 24), $this->suggested($b, 72), $this->suggested($b, 5),
        ];

        $orders = $this->create($products);

        $this->assertCount(2, $orders);
        $this->assertSame([3, 3], $orders->map(fn ($o) => $o->items()->count())->all());
        $this->assertSame(['draft', 'draft'], $orders->pluck('status')->all());
        $this->assertSame($this->owner->id, $orders[0]->created_by);
    }

    public function test_quantity_rounds_up_to_whole_purchase_units(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);
        $odd = $this->suggested($product->supplier, 49);
        $base = $this->suggested($product->supplier, 7, factor: 1);

        $order = $this->create([$product, $odd, $base])->first();

        $this->assertSame([2, 3, 7], $order->items->sortBy('product_unit_id')->pluck('quantity')->values()->all());
    }

    public function test_quantity_is_at_least_the_supplier_minimum_order(): void
    {
        $product = $this->suggested(Supplier::factory()->create(['min_order_qty' => 5]), 48);

        $this->assertSame(5, $this->create([$product])->first()->items->first()->quantity);
    }

    public function test_products_without_supplier_or_suggestion_or_already_on_a_draft_are_left_out(): void
    {
        $supplier = Supplier::factory()->create();
        $orphan = $this->suggested(null, 48);
        $none = $this->suggested($supplier, 0);
        $ok = $this->suggested($supplier, 24);

        $first = $this->create([$orphan, $none, $ok]);
        $again = $this->create([$ok]);

        $this->assertCount(1, $first);
        $this->assertSame(1, SupplierOrder::count());
        $this->assertSame(1, $first->first()->items()->count());
        $this->assertCount(0, $again);
    }

    public function test_marking_ordered_raises_on_order_by_quantity_times_factor_and_is_final(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);
        $order = $this->create([$product])->first();

        $this->actingAs($this->owner);
        app(MarkOrderOrdered::class)->handle($order);

        $this->assertSame(48, $product->fresh()->on_order);
        $this->assertSame('ordered', $order->fresh()->status);
        $audit = DB::table('audit_entries')->where('action', 'supplier_order.ordered')->get();
        $this->assertCount(1, $audit);
        $this->assertSame([SupplierOrder::class, $order->id, $this->owner->id], [$audit[0]->subject_type, $audit[0]->subject_id, $audit[0]->user_id]);
        $this->assertSame('ordered', json_decode($audit[0]->after, true)['status']);

        try {
            app(MarkOrderOrdered::class)->handle($order);
            $this->fail('A second mark must be refused.');
        } catch (ValidationException) {
        }
        $this->assertSame(48, $product->fresh()->on_order);
    }

    public function test_a_purchase_receipt_lowers_on_order(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);
        app(MarkOrderOrdered::class)->handle($this->create([$product])->first());

        app(ReceiveStock::class)->handle($product->supplier, [['product_unit_id' => $product->purchaseUnit()->id, 'quantity' => 1, 'unit_cost' => 24000]], $this->owner);

        $this->assertSame(24, $product->fresh()->on_order);
    }

    public function test_the_owner_edits_a_draft_in_whole_units_of_at_least_the_minimum(): void
    {
        $supplier = Supplier::factory()->create(['min_order_qty' => 2, 'whatsapp' => '6281234567890']);
        $product = $this->suggested($supplier, 48);
        $item = $this->create([$product])->first()->items->first();

        Livewire::actingAs($this->owner)->test(SupplierOrders::class)
            ->assertSee($supplier->name)->assertSee('6281234567890')
            ->call('setQuantity', $item->id, 1)->assertHasErrors('quantity')
            ->call('setQuantity', $item->id, '2.5')->assertHasErrors('quantity')
            ->call('setQuantity', $item->id, 4)->assertHasNoErrors();

        $this->assertSame(4, $item->fresh()->quantity);
    }

    public function test_whatsapp_numbers_read_in_the_local_form(): void
    {
        $supplier = Supplier::factory()->create(['whatsapp' => '6281233445566']);
        $this->create([$this->suggested($supplier, 24)]);

        foreach ([Restock::class, SupplierOrders::class, Suppliers::class] as $screen) {
            Livewire::actingAs($this->owner)->test($screen)->assertSee('0812 3344 5566');
        }
        // The link and the form keep the stored value.
        Livewire::actingAs($this->owner)->test(SupplierOrders::class)->assertSeeHtml('data-wa-number="6281233445566"');
        Livewire::actingAs($this->owner)->test(Suppliers::class)->call('edit', $supplier->id)->assertSet('whatsapp', '6281233445566');
    }

    public function test_the_order_page_offers_kirim_wa_with_a_number_and_salin_as_primary_without(): void
    {
        $with = Supplier::factory()->create(['name' => 'A Supplier', 'whatsapp' => '6281234567890']);
        $without = Supplier::factory()->create(['name' => 'B Supplier', 'whatsapp' => null]);
        $order = $this->create([$this->suggested($with, 24, name: 'Indomie Goreng'), $this->suggested($without, 24)])->first();
        $item = $order->items->first();

        Livewire::actingAs($this->owner)->test(SupplierOrders::class)
            ->assertSee('data-wa-order', false)->assertSee('data-wa-number="6281234567890"', false)
            ->assertSee('data-copy-order', false)->assertSee('Indomie Goreng')->assertSee('Kirim WA')
            ->assertSee('&quot;quantity&quot;:1', false)
            ->call('setQuantity', $item->id, 3)->assertSee('&quot;quantity&quot;:3', false)->assertDontSee('&quot;quantity&quot;:1,', false)
            ->call('confirmOrdered', $order->id)->call('cancel')->assertSee('&quot;quantity&quot;:3', false)
            ->call('select', $without->id)
            ->assertDontSee('data-wa-order', false)->assertSee('data-copy-order', false)
            ->assertSeeHtmlInOrder(['data-copy-order', 'data-copied']);
        $html = Livewire::actingAs($this->owner)->test(SupplierOrders::class)->call('select', $without->id)->html();
        $this->assertMatchesRegularExpression('/<button[^>]*data-copy-order[^>]*tk-btn--primary/', $html);
        $this->assertSame(1, substr_count($html, 'tk-btn--primary'));
    }

    public function test_one_draft_is_open_and_the_others_are_one_line_with_count_and_estimate(): void
    {
        $a = Supplier::factory()->create(['name' => 'A Supplier']);
        $b = Supplier::factory()->create(['name' => 'B Supplier']);
        $first = $this->suggested($a, 24, name: 'Indomie Goreng');
        $second = $this->suggested($b, 48, name: 'Teh Botol');
        $first->update(['cost_price' => 1000]);
        $second->update(['cost_price' => 500]);
        $this->create([$first, $second]);

        Livewire::actingAs($this->owner)->test(SupplierOrders::class)
            ->assertSee('Indomie Goreng')->assertDontSee('Teh Botol')->assertSee('1 dus (24)')->assertSee('Rp24.000')
            // The closed draft: name, products and estimate only.
            ->assertSee('B Supplier')->assertSee('1 produk · Rp24.000')
            ->call('select', $b->id)->assertDispatched('draft-opened')->assertSee('Teh Botol')->assertDontSee('Indomie Goreng')->assertSee('2 dus (48)');
    }

    // D16: the five latest ordered orders, newest first; drafts are not among them.
    public function test_the_last_five_ordered_orders_are_listed_newest_first(): void
    {
        foreach (range(1, 7) as $i) {
            $product = $this->suggested(Supplier::factory()->create(['name' => "Toko $i"]), 24);
            $product->update(['cost_price' => 100]);
            $order = $this->create([$product])->first();
            if ($i < 7) {
                app(MarkOrderOrdered::class)->handle($order);
                DB::table('supplier_orders')->where('id', $order->id)->update(['ordered_at' => now()->subDays(10 - $i)]);
            }
        }

        Livewire::actingAs($this->owner)->test(SupplierOrders::class)
            ->assertViewHas('ordered', fn ($orders) => $orders->pluck('supplier.name')->all() === ['Toko 6', 'Toko 5', 'Toko 4', 'Toko 3', 'Toko 2'])
            ->assertSee('Sudah dipesan')->assertSee('1 produk · perkiraan Rp2.400')->assertSee('Catat barang masuk');
    }

    public function test_an_ordered_order_cannot_be_edited_or_discarded(): void
    {
        $order = $this->create([$this->suggested(Supplier::factory()->create(), 48)])->first();
        $item = $order->items->first();
        app(MarkOrderOrdered::class)->handle($order);

        Livewire::actingAs($this->owner)->test(SupplierOrders::class)->call('setQuantity', $item->id, 9)->assertNotFound();
        Livewire::actingAs($this->owner)->test(SupplierOrders::class)->call('discard', $order->id)->assertNotFound();

        $this->assertSame(2, $item->fresh()->quantity);
        $this->assertSame(1, SupplierOrder::count());
    }

    public function test_the_owner_marks_ordered_through_the_confirm_sheet_and_can_discard_a_draft(): void
    {
        $a = $this->suggested(Supplier::factory()->create(), 24);
        $b = $this->suggested(Supplier::factory()->create(), 24);
        [$orderA, $orderB] = $this->create([$a, $b])->all();

        Livewire::actingAs($this->owner)->test(SupplierOrders::class)
            ->call('confirmOrdered', $orderA->id)->assertSee('Tandai sudah dipesan')
            ->call('markOrdered', $orderA->id)
            ->call('confirmDiscard', $orderB->id)->call('discard', $orderB->id);

        $this->assertSame(24, $a->fresh()->on_order); // 1 dus of 24
        $this->assertSame(0, $b->fresh()->on_order);
        $this->assertNull(SupplierOrder::find($orderB->id));
    }

    // D15: the stepper's quantities, in purchase units.
    public function test_given_quantities_replace_the_suggestion_but_not_the_minimum_and_zero_leaves_a_product_out(): void
    {
        $a = Supplier::factory()->create(['min_order_qty' => 3]);
        $b = Supplier::factory()->create();
        [$more, $under, $zero] = [$this->suggested($a, 96), $this->suggested($a, 96), $this->suggested($a, 96)];
        $other = $this->suggested($b, 24);
        $untouched = $this->suggested($b, 48);
        $outside = $this->suggested($b, 24);

        $orders = app(CreateSupplierOrders::class)->handle(
            [$more->id, $under->id, $zero->id, $other->id, $untouched->id],
            $this->owner,
            [$more->id => 7, $under->id => 1, $zero->id => 0, $other->id => 999999, $outside->id => 9],
        );

        $this->assertCount(2, $orders);
        $quantity = DB::table('supplier_order_items as i')->join('product_units as u', 'u.id', '=', 'i.product_unit_id')
            ->pluck('i.quantity', 'u.product_id')->all();
        // $outside is not among the ids, so its quantity is ignored.
        $this->assertEquals([$more->id => 7, $under->id => 3, $other->id => 100000, $untouched->id => 2], $quantity);
    }

    public function test_a_supplier_whose_products_are_all_zero_gets_no_draft(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);

        $this->assertCount(0, app(CreateSupplierOrders::class)->handle([$product->id], $this->owner, [$product->id => -5]));
        $this->assertSame(0, SupplierOrder::count());
    }

    // ORD-3: the forecast run stays until the next refresh, so what was just ordered must not be drafted again.
    public function test_what_was_marked_ordered_starts_at_zero_and_is_not_drafted_again(): void
    {
        $product = $this->suggested(Supplier::factory()->create(['min_order_qty' => 2]), 48);
        app(MarkOrderOrdered::class)->handle($this->create([$product])->first());
        $page = fn () => Livewire::actingAs($this->owner)->test(Restock::class);

        $page()->assertSee('Sudah dipesan')->assertSee('0 dus')
            ->assertViewHas('suppliers', fn ($list) => [$list[0]['count'], $list[0]['cost']] === [0, 0])
            ->call('createOrders')->assertHasErrors('packs');
        $this->assertSame(1, SupplierOrder::count());

        $page()->call('step', $product->id, 1)->assertSee('2 dus (48)')->call('createOrders')->assertHasNoErrors();
        $this->assertSame(2, SupplierOrder::where('status', 'draft')->sole()->items()->sole()->quantity);
    }

    /** Receives whole purchase units of the product a minute from now, after the run was made. */
    private function receive(Product $product, int $quantity = 2): void
    {
        $this->travel(1)->minutes();
        app(ReceiveStock::class)->handle($product->supplier, [['product_unit_id' => $product->purchaseUnit()->id, 'quantity' => $quantity, 'unit_cost' => 24000]], $this->owner);
    }

    private function quantityShown(Product $product): int
    {
        $row = Livewire::actingAs($this->owner)->test(Restock::class)->viewData('toOrder')->firstWhere('productId', $product->id);

        return $row['packs'];
    }

    // on_order falls back once the goods are in, while the run that suggested them is still the one shown.
    public function test_goods_received_since_the_run_are_not_suggested_again(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);
        app(MarkOrderOrdered::class)->handle($this->create([$product])->first());
        $this->receive($product);
        $this->assertSame(0, $product->fresh()->on_order);

        Livewire::actingAs($this->owner)->test(Restock::class)->assertSee('Sudah masuk')->assertSee('0 dus')
            ->call('createOrders')->assertHasErrors('packs');
        $this->assertSame(0, SupplierOrder::where('status', 'draft')->count());
        Livewire::actingAs($this->owner)->test(Restock::class)->call('step', $product->id, 1)->call('createOrders')->assertHasNoErrors();
        $this->assertSame(1, SupplierOrder::where('status', 'draft')->count());
    }

    // The order pending at the run is received and a new one no larger is ordered: on_order is not above its snapshot.
    public function test_a_receipt_covers_a_new_order_that_does_not_exceed_the_snapshot(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);
        app(MarkOrderOrdered::class)->handle($this->create([$product])->first());
        ForecastResult::query()->update(['on_order_snapshot' => 48]);
        $this->receive($product);
        app(MarkOrderOrdered::class)->handle($this->create([$product])->first());
        $this->assertSame(48, $product->fresh()->on_order);

        $this->assertSame(0, $this->quantityShown($product));
    }

    public function test_an_older_receipt_and_a_customer_return_change_nothing_and_a_new_run_suggests_again(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);
        $this->travel(-10)->minutes();
        $this->receive($product);
        $this->travelBack();
        $this->travel(1)->minutes();
        $sale = $this->sell($this->owner, [[$product->baseUnit(), 2]]);
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);
        app(CorrectSale::class)->void($this->sell($this->owner, [[$product->baseUnit(), 1]]), 'Salah ketik', $this->owner);
        app(AdjustStock::class)->handle($product, 5, 'Hitung ulang', $this->owner);
        $this->assertSame(2, $this->quantityShown($product));

        $this->receive($product);
        $this->assertSame(0, $this->quantityShown($product));

        $this->travel(1)->minutes();
        $run = ForecastRun::create(['status' => 'succeeded', 'started_at' => now(), 'finished_at' => now()]);
        ForecastResult::sole()->replicate()->forceFill(['forecast_run_id' => $run->id])->save();
        $this->assertSame(2, $this->quantityShown($product));
    }

    // A receipt recorded while the run was being made is after its snapshots, so it counts.
    public function test_a_receipt_recorded_while_the_run_was_being_made_counts(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 48);
        $this->receive($product);
        $this->run->update(['finished_at' => now()->addMinutes(2)]);

        $this->assertSame(0, $this->quantityShown($product));
    }

    public function test_the_advice_page_queries_do_not_grow_with_the_rows(): void
    {
        $supplier = Supplier::factory()->create();
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($this->owner)->test(Restock::class);

            return count(DB::getQueryLog());
        };
        $this->receive($this->suggested($supplier, 48));
        $one = $count();
        foreach (range(1, 4) as $i) {
            $this->receive($this->suggested($supplier, 48));
        }

        $this->assertSame($one, $count());
    }

    public function test_a_drafted_row_links_to_the_drafts_supplier_when_the_products_supplier_changed_or_was_removed(): void
    {
        [$drafted, $other] = [Supplier::factory()->create(), Supplier::factory()->create()];
        $product = $this->suggested($drafted, 24);
        $this->create([$product]);
        $link = route('restock.orders', ['supplier' => $drafted->id]);

        foreach ([$other->id, null] as $now) {
            $product->update(['supplier_id' => $now]);
            Livewire::actingAs($this->owner)->test(Restock::class)->assertSee('Sudah di draf')->assertSeeHtml($link)
                ->assertDontSeeHtml(route('products', ['edit' => $product->id]));
        }
    }

    public function test_a_quantity_that_is_not_an_integer_orders_nothing(): void
    {
        $supplier = Supplier::factory()->create();
        [$text, $array, $null, $good] = [$this->suggested($supplier, 24), $this->suggested($supplier, 24), $this->suggested($supplier, 24), $this->suggested($supplier, 24)];

        $orders = app(CreateSupplierOrders::class)->handle([$text->id, $array->id, $null->id, $good->id], $this->owner,
            [$text->id => 'banyak', $array->id => [5], $null->id => null, $good->id => 3]);

        $this->assertSame([3], $orders->sole()->items()->pluck('quantity')->all());
    }

    public function test_the_stepper_jumps_between_zero_and_the_minimum_and_creates_one_supplier_or_all(): void
    {
        $a = Supplier::factory()->create(['name' => 'A', 'min_order_qty' => 3]);
        $b = Supplier::factory()->create(['name' => 'B']);
        $one = $this->suggested($a, 24, name: 'Satu');
        $two = $this->suggested($b, 24, name: 'Dua');
        $orphan = $this->suggested(null, 48, name: 'Tanpa Supplier');

        $page = Livewire::actingAs($this->owner)->test(Restock::class)->assertSee('Belum ada supplier')->assertSee('Buat semua pesanan')
            // The suggestion of 1 dus is raised to the minimum of 3; down from there is 0, up from 0 is 3.
            ->assertSee('3 dus (72)')
            ->call('step', $one->id, -1)->assertSee('0 dus')
            ->call('step', $one->id, -1)->assertSee('0 dus')
            ->call('step', $one->id, 1)->assertSee('3 dus (72)')
            ->call('step', $one->id, 1)->assertSee('4 dus (96)')
            // Products that cannot be ordered take no quantity.
            ->call('step', $orphan->id, 1)->call('step', 999999, 1)->assertSet('packs', [$one->id => 4]);

        $page->call('createOrders', $a->id)->assertRedirect(route('restock.orders', ['supplier' => $a->id]));
        $this->assertSame([[$a->id, 4]], SupplierOrder::with('items')->get()->map(fn ($o) => [$o->supplier_id, $o->items->sole()->quantity])->all());

        // The drafted product is shown as such, and creating everything adds only the other supplier's draft.
        Livewire::actingAs($this->owner)->test(Restock::class)->assertSee('Sudah di draf')->assertDontSee('Buat semua pesanan')
            ->call('createOrders')->assertRedirect(route('restock.orders'));
        $this->assertSame(2, SupplierOrder::count());
        $this->assertSame(0, $two->fresh()->on_order);
    }

    public function test_the_quantities_cannot_be_written_from_the_browser_and_zero_everywhere_creates_nothing(): void
    {
        $product = $this->suggested(Supplier::factory()->create(), 24);
        $page = Livewire::actingAs($this->owner)->test(Restock::class);

        try {
            $page->set('packs', [$product->id => 50]);
            $this->fail('The quantities are set by the stepper only.');
        } catch (CannotUpdateLockedPropertyException) {
        }

        Livewire::actingAs($this->owner)->test(Restock::class)->call('step', $product->id, -1)->call('createOrders')->assertHasErrors('packs');
        $this->assertSame(0, SupplierOrder::count());
    }

    public function test_the_order_page_opens_the_supplier_named_in_the_address(): void
    {
        $a = Supplier::factory()->create(['name' => 'A Supplier']);
        $b = Supplier::factory()->create(['name' => 'B Supplier']);
        $this->create([$this->suggested($a, 24), $this->suggested($b, 24)]);

        Livewire::actingAs($this->owner)->withQueryParams(['supplier' => $b->id])->test(SupplierOrders::class)->assertSet('supplierId', $b->id);
        Livewire::actingAs($this->owner)->withQueryParams(['supplier' => 'x'])->test(SupplierOrders::class)->assertSet('supplierId', null);
    }

    public function test_a_product_on_an_order_is_deactivated_not_deleted_and_a_supplier_with_orders_is_kept(): void
    {
        $supplier = Supplier::factory()->create();
        $product = $this->suggested($supplier, 48);
        $this->create([$product]);

        Livewire::actingAs($this->owner)->test(Products::class)->call('remove', $product->id)->assertHasNoErrors();
        $this->assertNotNull($product->fresh()->deactivated_at);

        $empty = Supplier::factory()->create();
        SupplierOrder::create(['supplier_id' => $empty->id, 'status' => 'ordered', 'created_by' => $this->owner->id]);
        Livewire::actingAs($this->owner)->test(Suppliers::class)->call('delete', $empty->id)->assertHasErrors('delete');
        $this->assertNotNull(Supplier::find($empty->id));
    }

    public function test_a_kasir_cannot_reach_or_use_any_of_it(): void
    {
        $kasir = User::factory()->kasir()->create();
        $order = $this->create([$this->suggested(Supplier::factory()->create(), 48)])->first();

        $this->actingAs($kasir)->get('/restock/orders')->assertForbidden();
        Livewire::actingAs($kasir)->test(Restock::class)->assertForbidden();
        $this->actingAs($kasir);
        Livewire::test(SupplierOrders::class)->assertForbidden();
        $this->assertSame('draft', $order->fresh()->status);
    }
}

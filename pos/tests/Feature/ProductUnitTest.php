<?php

namespace Tests\Feature;

use App\Livewire\Products;
use App\Models\Category;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** UNIT-1, UNIT-3, CAT-2, CAT-5: units, barcodes and sell-price history. */
class ProductUnitTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->actingAs($this->owner);
    }

    private function editing(Product $product): Testable
    {
        return Livewire::test(Products::class)->call('edit', $product->id);
    }

    private function withDus(Testable $form, array $dus = []): Testable
    {
        $form->call('addUnit');
        $i = count($form->get('units')) - 1;
        foreach (['name' => 'dus', 'factor' => '24', 'sell_price' => '80000', 'barcode' => '', ...$dus] as $field => $value) {
            $form->set("units.$i.$field", $value);
        }

        return $form;
    }

    public function test_a_second_factor_1_unit_is_refused_by_the_form_and_the_database(): void
    {
        $product = Product::factory()->create();

        $this->withDus($this->editing($product), ['factor' => '1'])->call('save')->assertHasErrors(['units.1.factor' => 'min']);
        $this->assertSame(1, $product->units()->count());

        $this->expectException(QueryException::class);
        ProductUnit::factory()->for($product)->create(['factor' => 1]);
    }

    public function test_a_duplicate_factor_is_refused_by_the_form_and_the_database(): void
    {
        $product = Product::factory()->create();
        ProductUnit::factory()->for($product)->create(['factor' => 24, 'name' => 'dus']);

        $this->withDus($this->editing($product), ['name' => 'karton'])->call('save')->assertHasErrors(['units.2.factor' => 'distinct']);
        $this->assertSame(2, $product->units()->count());

        $this->expectException(QueryException::class);
        ProductUnit::factory()->for($product)->create(['factor' => 24]);
    }

    public function test_the_base_unit_keeps_factor_1_and_cannot_be_removed(): void
    {
        $product = Product::factory()->create();

        $this->editing($product)
            ->set('units.0.factor', '6')
            ->call('removeUnit', 0)
            ->assertCount('units', 1)
            ->call('save')
            ->assertHasErrors(['units.0.factor']);

        $this->assertSame(1, $product->baseUnit()->factor);
        $this->assertNull($product->baseUnit()->deactivated_at);
    }

    public function test_re_keyed_units_on_edit_are_refused_and_the_base_unit_stays_active(): void
    {
        $product = Product::factory()->create();

        $this->editing($product)
            ->set('units', [1 => ['id' => null, 'name' => 'dus', 'factor' => '24', 'sell_price' => '80000', 'barcode' => '']])
            ->set('purchase_factor', '24')
            ->call('save')
            ->assertHasErrors(['units.0.factor']);

        $this->assertNull($product->baseUnit()->deactivated_at);
        $this->assertSame(1, $product->units()->count());
    }

    public function test_re_keyed_units_on_create_cannot_save_a_product_without_a_base_unit(): void
    {
        $category = Category::factory()->create();

        Livewire::test(Products::class)
            ->call('create')
            ->set('name', 'Gula')
            ->set('category_id', $category->id)
            ->set('cost_price', '12000')
            ->set('units', [1 => ['id' => null, 'name' => 'dus', 'factor' => '24', 'sell_price' => '80000', 'barcode' => '']])
            ->set('purchase_factor', '24')
            ->call('save')
            ->assertHasErrors(['units.0.factor']);

        $this->assertSame(0, Product::count());
    }

    public function test_removing_a_unit_deactivates_it_and_adding_it_back_reuses_it(): void
    {
        $product = Product::factory()->create();
        $dus = ProductUnit::factory()->for($product)->create(['factor' => 24, 'name' => 'dus']);
        $product->update(['purchase_unit_id' => $dus->id]);

        $this->editing($product)->assertSet('purchase_factor', 24)->call('removeUnit', 1)->assertSet('purchase_factor', 1)
            ->call('save')->assertHasNoErrors();

        $this->assertNotNull($dus->refresh()->deactivated_at);
        $this->assertModelExists($dus);
        $this->assertTrue($product->refresh()->purchaseUnit()->is($product->baseUnit()));
        $this->editing($product)->assertCount('units', 1);

        $this->withDus($this->editing($product), ['name' => 'dus besar', 'sell_price' => '82000'])->call('save')->assertHasNoErrors();

        $dus->refresh();
        $this->assertNull($dus->deactivated_at);
        $this->assertSame(['dus besar', 82000], [$dus->name, $dus->sell_price]);
        $this->assertSame(2, $product->units()->count());
    }

    public function test_a_barcode_is_unique_across_all_units_trimmed_and_at_most_32_characters(): void
    {
        $taken = Product::factory()->create();
        $taken->baseUnit()->update(['barcode' => '8998866200301']);
        $product = Product::factory()->create();

        $this->editing($product)->set('units.0.barcode', '8998866200301')->call('save')->assertHasErrors(['units.0.barcode' => 'unique']);
        $this->editing($product)->set('units.0.barcode', str_repeat('1', 33))->call('save')->assertHasErrors(['units.0.barcode' => 'max']);
        $this->withDus($this->editing($product)->set('units.0.barcode', '111'), ['barcode' => '111'])->call('save')
            ->assertHasErrors(['units.1.barcode' => 'distinct']);

        $this->editing($product)->set('units.0.barcode', '  8991002101234  ')->call('save')->assertHasNoErrors();
        $this->assertSame('8991002101234', $product->baseUnit()->barcode);

        $this->editing($product)->set('units.0.barcode', '   ')->call('save')->assertHasNoErrors();
        $this->assertNull($product->baseUnit()->barcode);

        $this->expectException(QueryException::class);
        ProductUnit::factory()->for($product)->create(['barcode' => '8998866200301']);
    }

    public function test_a_unit_price_change_writes_price_history_and_an_audit_entry(): void
    {
        $product = Product::factory()->create();
        $base = $product->baseUnit();
        $base->update(['sell_price' => 3000]);
        PriceChange::query()->delete();
        DB::table('audit_entries')->delete();

        $this->editing($product)->set('units.0.sell_price', '3500')->call('save')->assertHasNoErrors();

        $change = PriceChange::sole();
        $this->assertSame([$base->id, 3500, []], [$change->product_unit_id, $change->sell_price, $change->tiers]);

        $audit = DB::table('audit_entries')->where('action', 'product_unit.updated')->sole();
        $this->assertSame($this->owner->id, (int) $audit->user_id);
        $this->assertSame(['sell_price' => 3000], json_decode($audit->before, true));
        $this->assertSame(['sell_price' => 3500], json_decode($audit->after, true));

        // A name change is audited but is not a price change.
        $this->editing($product)->set('units.0.name', 'bungkus')->call('save')->assertHasNoErrors();
        $this->assertSame(1, PriceChange::count());
        $this->assertSame(2, DB::table('audit_entries')->where('action', 'product_unit.updated')->count());
    }

    public function test_a_new_unit_writes_its_first_price_history_row(): void
    {
        $product = Product::factory()->create();

        $this->withDus($this->editing($product))->call('save')->assertHasNoErrors();

        $dus = $product->units()->where('factor', 24)->sole();
        $this->assertSame(80000, PriceChange::where('product_unit_id', $dus->id)->sole()->sell_price);
    }

    public function test_the_database_refuses_negative_money_stock_and_factors(): void
    {
        $product = Product::factory()->create();

        // A fresh model per write, so one failed write cannot leave a dirty column that trips the next CHECK.
        foreach ([
            'product_units_sell_price' => fn () => $product->baseUnit()->update(['sell_price' => -1]),
            'product_units_factor' => fn () => ProductUnit::factory()->for($product)->create(['factor' => 0]),
            'products_cost_price' => fn () => Product::find($product->id)->forceFill(['cost_price' => -1])->save(),
            'products_stock_on_hand' => fn () => Product::find($product->id)->forceFill(['stock_on_hand' => -1])->save(),
            'products_on_order' => fn () => Product::find($product->id)->forceFill(['on_order' => -1])->save(),
        ] as $constraint => $write) {
            try {
                DB::transaction($write);
                $this->fail("$constraint accepted a bad write.");
            } catch (QueryException $e) {
                $this->assertStringContainsString($constraint, $e->getMessage());
            }
        }

        $this->assertSame(0, $product->refresh()->stock_on_hand);
    }

    public function test_price_change_times_keep_their_sub_second_part(): void
    {
        $at = now()->setMicrosecond(123456);
        $change = PriceChange::factory()->create(['effective_at' => $at]);

        $this->assertSame(123456, $change->refresh()->effective_at->microsecond);
    }

    public function test_a_purchase_unit_must_belong_to_the_same_product(): void
    {
        $product = Product::factory()->create();
        $foreign = ProductUnit::factory()->create(['factor' => 12]);

        $this->expectException(QueryException::class);
        $product->update(['purchase_unit_id' => $foreign->id]);
    }

    public function test_a_tampered_unit_id_cannot_touch_another_products_unit(): void
    {
        $product = Product::factory()->create();
        $foreign = ProductUnit::factory()->create(['factor' => 12, 'sell_price' => 50000]);

        $this->withDus($this->editing($product))->set('units.1.id', $foreign->id)->call('save')->assertHasNoErrors();

        $this->assertSame([$foreign->product_id, 50000], [$foreign->refresh()->product_id, $foreign->sell_price]);
        $this->assertSame(2, $product->units()->count());
    }
}

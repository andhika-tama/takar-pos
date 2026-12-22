<?php

namespace Tests\Feature;

use App\Actions\ReceiveStock;
use App\Livewire\Categories;
use App\Livewire\Products;
use App\Livewire\Settings;
use App\Livewire\Suppliers;
use App\Models\Category;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** CAT-1..CAT-5, UNIT-1, UNIT-4: the Owner manages categories, suppliers, products and shop settings. */
class CatalogTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
    }

    public function test_catalog_screens_are_for_the_owner_only(): void
    {
        $kasir = User::factory()->kasir()->create();

        foreach (['/categories', '/suppliers', '/products', '/settings'] as $path) {
            $this->actingAs($this->owner)->get($path)->assertOk();
            $this->actingAs($kasir)->get($path)->assertForbidden();
        }

        foreach ([Categories::class, Suppliers::class, Products::class, Settings::class] as $component) {
            Livewire::actingAs($kasir)->test($component)->assertForbidden();
        }
    }

    public function test_the_owner_creates_edits_and_deletes_a_category(): void
    {
        Livewire::actingAs($this->owner)->test(Categories::class)
            ->call('create')->set('name', 'Sembako')->call('save')->assertHasNoErrors();
        $category = Category::sole();
        $this->assertSame('Sembako', $category->name);

        Livewire::actingAs($this->owner)->test(Categories::class)
            ->call('create')->set('name', 'Sembako')->call('save')->assertHasErrors(['name' => 'unique']);

        Livewire::actingAs($this->owner)->test(Categories::class)
            ->call('edit', $category->id)->assertSet('name', 'Sembako')
            ->set('name', 'Bahan pokok')->call('save')->assertHasNoErrors();
        $this->assertSame('Bahan pokok', $category->refresh()->name);

        Livewire::actingAs($this->owner)->test(Categories::class)
            ->call('confirmDelete', $category->id)->assertSee(__('Delete :name?', ['name' => 'Bahan pokok']))
            ->call('delete', $category->id);
        $this->assertModelMissing($category);
    }

    public function test_a_category_in_use_is_not_deleted(): void
    {
        $product = Product::factory()->create();

        Livewire::actingAs($this->owner)->test(Categories::class)
            ->call('delete', $product->category_id)
            ->assertHasErrors('delete');

        $this->assertModelExists($product->category);
    }

    public function test_the_owner_manages_suppliers_with_a_normalised_whatsapp_number(): void
    {
        Livewire::actingAs($this->owner)->test(Suppliers::class)
            ->call('create')
            ->set('name', 'CV Maju Jaya')
            ->set('lead_time_days', '5')
            ->set('min_order_qty', '2')
            ->set('whatsapp', '0812-3456-7890')
            ->call('save')
            ->assertHasNoErrors();

        $supplier = Supplier::sole();
        $this->assertSame('6281234567890', $supplier->whatsapp);
        $this->assertSame(5, $supplier->lead_time_days);
        $this->assertSame(2, $supplier->min_order_qty);

        Livewire::actingAs($this->owner)->test(Suppliers::class)
            ->call('edit', $supplier->id)
            ->set('lead_time_days', '')
            ->set('whatsapp', '')
            ->call('save')
            ->assertHasNoErrors();

        $supplier->refresh();
        $this->assertNull($supplier->lead_time_days);
        $this->assertNull($supplier->whatsapp);
    }

    public function test_supplier_input_is_validated(): void
    {
        $component = Livewire::actingAs($this->owner)->test(Suppliers::class)
            ->call('create')
            ->set('name', 'UD Sumber')
            ->set('lead_time_days', '-1')
            ->set('min_order_qty', '0')
            ->set('whatsapp', '12345')
            ->call('save')
            ->assertHasErrors(['lead_time_days' => 'min', 'min_order_qty' => 'min', 'whatsapp']);

        $this->assertSame(__('Enter a mobile number such as 0812 3456 7890.'), $component->errors()->first('whatsapp'));
        $this->assertSame(0, Supplier::count());
    }

    public function test_an_open_delete_sheet_does_not_carry_one_row_into_another(): void
    {
        [$a, $b] = Category::factory()->count(2)->create()->all();
        Livewire::actingAs($this->owner)->test(Categories::class)
            ->call('edit', $a->id)->call('confirmDelete', $a->id)->call('create')
            ->assertSet('name', '')->assertSet('editingId', null)->assertSet('confirmingId', null)
            ->set('name', 'Baru')->call('confirmDelete', $a->id)->call('save')
            ->assertSet('name', '')->assertSet('confirmingId', null)
            ->call('confirmDelete', $a->id)->call('edit', $b->id)->assertSet('confirmingId', null);

        [$c, $d] = Supplier::factory()->count(2)->create()->all();
        Livewire::actingAs($this->owner)->test(Suppliers::class)
            ->call('edit', $c->id)->set('whatsapp', '0812 3456 7890')->call('confirmDelete', $c->id)->call('create')
            ->assertSet('whatsapp', '')->assertSet('name', '')->assertSet('editingId', null)->assertSet('confirmingId', null)
            ->set('name', 'Baru')->set('whatsapp', '0812 3456 7890')->call('confirmDelete', $c->id)->call('save')
            ->assertHasNoErrors()->assertSet('name', '')->assertSet('whatsapp', '')->assertSet('confirmingId', null)
            ->call('confirmDelete', $c->id)->call('edit', $d->id)->assertSet('confirmingId', null)->assertSet('name', $d->name);
    }

    public function test_the_phone_save_bar_says_when_something_is_still_wrong(): void
    {
        $line = __('Something still needs correcting.');
        Livewire::actingAs($this->owner)->test(Settings::class)
            ->assertDontSee($line)->set('business_name', '')->call('save')->assertSee($line);
        Livewire::actingAs($this->owner)->test(Categories::class)->call('create')->call('save')->assertSee($line);

        // A refused delete has its own banner; it is nothing to correct in the form.
        $used = Product::factory()->for(Category::factory())->create()->category;
        Livewire::actingAs($this->owner)->test(Categories::class)->call('delete', $used->id)->assertHasErrors('delete')->assertDontSee($line);
    }

    public function test_a_supplier_with_only_goods_received_says_why_it_has_no_delete_button(): void
    {
        $unit = Product::factory()->create()->baseUnit();
        $supplier = Supplier::factory()->create();
        $why = 'Ada barang masuk, tidak bisa dihapus';
        $delete = "confirmDelete({$supplier->id})";

        Livewire::actingAs($this->owner)->test(Suppliers::class)->assertSee($delete)->assertDontSee($why);
        app(ReceiveStock::class)->handle($supplier, [['product_unit_id' => $unit->id, 'quantity' => 1, 'unit_cost' => 1000]], $this->owner);
        Livewire::actingAs($this->owner)->test(Suppliers::class)->assertDontSee($delete)->assertSee($why);
    }

    public function test_a_supplier_in_use_is_not_deleted(): void
    {
        $product = Product::factory()->for(Supplier::factory())->create();

        Livewire::actingAs($this->owner)->test(Suppliers::class)
            ->call('delete', $product->supplier_id)
            ->assertHasErrors('delete');

        $this->assertModelExists($product->supplier);
    }

    public function test_a_new_product_gets_a_base_unit_with_factor_1_and_a_price_history_row(): void
    {
        $category = Category::factory()->create();

        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('create')
            ->assertSet('units.0.factor', 1)
            ->set('name', 'Indomie Goreng')
            ->set('category_id', $category->id)
            ->set('cost_price', '2800')
            ->set('low_stock_threshold', '10')
            ->set('units.0.name', 'pcs')
            ->set('units.0.sell_price', '3500')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showForm', false);

        $product = Product::sole();
        $this->assertSame(2800, $product->cost_price);
        $this->assertSame(10, $product->low_stock_threshold);
        $this->assertSame(0, $product->stock_on_hand);
        $this->assertSame(0, $product->on_order);
        $this->assertNull($product->deactivated_at);

        $base = $product->baseUnit();
        $this->assertSame(['pcs', 1, 3500, null], [$base->name, $base->factor, $base->sell_price, $base->barcode]);
        $this->assertSame(1, $product->units()->count());

        $change = PriceChange::sole();
        $this->assertSame([$base->id, 3500, []], [$change->product_unit_id, $change->sell_price, $change->tiers]);
        $this->assertNotNull($change->effective_at);
    }

    public function test_product_input_is_validated(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('create')
            ->set('cost_price', '-1')
            ->set('units.0.name', '')
            ->call('save')
            ->assertHasErrors([
                'name' => 'required',
                'category_id' => 'required',
                'cost_price' => 'min',
                'units.0.name' => 'required',
                'units.0.sell_price' => 'required',
            ]);

        $this->assertSame(0, Product::count());
        $this->assertSame(0, ProductUnit::count());
    }

    public function test_the_purchase_unit_defaults_to_the_base_unit_and_can_be_a_larger_unit(): void
    {
        $product = Product::factory()->create();
        $this->assertTrue($product->purchaseUnit()->is($product->baseUnit()));

        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('edit', $product->id)
            ->assertSet('purchase_factor', 1)
            ->call('addUnit')
            ->set('units.1.name', 'dus')
            ->set('units.1.factor', '24')
            ->set('units.1.sell_price', '80000')
            ->set('purchase_factor', '24')
            ->call('save')
            ->assertHasNoErrors();

        $product->refresh();
        $this->assertSame('dus', $product->purchaseUnit()->name);
        $this->assertSame(24, $product->purchaseUnit()->factor);
    }

    public function test_a_product_without_history_reads_hapus_and_is_deleted_with_its_units_and_price_history(): void
    {
        $product = Product::factory()->create(['name' => 'Kopi Kapal Api']);
        $dus = ProductUnit::factory()->for($product)->create(['factor' => 10]);
        $product->update(['purchase_unit_id' => $dus->id]);
        $unitIds = [$product->baseUnit()->id, $dus->id];
        $other = Product::factory()->create();
        $this->assertFalse($product->hasHistory());

        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('edit', $product->id)
            ->assertSeeHtml('wire:click="confirmRemove('.$product->id.')"')
            ->call('confirmRemove', $product->id)
            ->assertSee(__('Delete :name?', ['name' => 'Kopi Kapal Api']))
            ->assertSeeText(__('Delete'))
            ->assertDontSeeText(__('Deactivate'))
            ->call('remove', $product->id);

        $this->assertModelMissing($product);
        $this->assertSame(0, ProductUnit::whereIn('id', $unitIds)->count());
        $this->assertSame(0, PriceChange::whereIn('product_unit_id', $unitIds)->count());
        $this->assertSame(1, PriceChange::count()); // the other product's base unit
        $this->assertModelExists($other);
    }

    public function test_a_deactivated_product_can_be_activated_again(): void
    {
        $product = Product::factory()->create(['deactivated_at' => now()]);

        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->set('filter', 'nonaktif')
            ->call('edit', $product->id)
            ->assertSeeHtml('wire:click="activate('.$product->id.')"')
            ->call('activate', $product->id);

        $this->assertNull($product->refresh()->deactivated_at);
    }

    public function test_stock_fields_have_no_input_on_the_product_form(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('create')
            ->assertDontSeeHtml('stock_on_hand')
            ->assertDontSeeHtml('on_order');

        $this->assertNotContains('stock_on_hand', (new Product)->getFillable());
        $this->assertNotContains('on_order', (new Product)->getFillable());
    }

    public function test_shop_settings_exist_with_defaults_and_the_owner_edits_them(): void
    {
        $this->assertSame(1, ShopSetting::count()); // seeded by the migration, not by a page view
        $this->assertSame(0, DB::table('audit_entries')->where('action', 'shop_setting.created')->count());
        $settings = ShopSetting::current();
        $this->assertSame([1, 'Asia/Jakarta', false, 90, 7, 1000, 0, null], [
            $settings->id, $settings->time_zone, $settings->tax_enabled, $settings->service_level, $settings->review_period_days,
            $settings->min_margin_bp, $settings->default_opening_float, $settings->owner_whatsapp,
        ]);
        $this->assertTrue(ShopSetting::current()->is($settings));

        $this->actingAs($this->owner);
        Livewire::test(Settings::class)
            ->set('business_name', 'Warung Bu Sari')
            ->set('address', 'Jl. Melati 3')
            ->set('time_zone', 'Asia/Makassar')
            ->set('tax_enabled', true)
            ->set('tax_rate', '11,5')
            ->set('service_level', '95')
            ->set('review_period_days', '14')
            ->set('min_margin', '12')
            ->set('default_opening_float', '200000')
            ->set('owner_whatsapp', '+62 812 3456 7890')
            ->call('save')
            ->assertHasNoErrors();

        $settings->refresh();
        $this->assertSame(
            ['Warung Bu Sari', 'Jl. Melati 3', 'Asia/Makassar', true, 1150, 95, 14, 1200, 200000, '6281234567890'],
            [$settings->business_name, $settings->address, $settings->time_zone, $settings->tax_enabled, $settings->tax_rate_bp,
                $settings->service_level, $settings->review_period_days, $settings->min_margin_bp, $settings->default_opening_float,
                $settings->owner_whatsapp],
        );
        $this->assertSame(1, ShopSetting::count());

        Livewire::test(Settings::class)->assertSet('tax_rate', '11,5')->assertSet('min_margin', '12');

        $this->assertTrue(DB::table('audit_entries')->where('action', 'shop_setting.updated')->exists());
    }

    /** Livewire drops flashed text after each answer, so a refused save does not repeat "saved" next to "still needs correcting". */
    public function test_a_refused_save_right_after_a_good_one_no_longer_says_saved(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(Settings::class)
            ->set('business_name', 'Warung Bu Sari')->call('save')->assertHasNoErrors()->assertSee('Pengaturan tersimpan.')
            // One request, as the browser sends it: a set() of its own would already use up a next request.
            ->update([['method' => 'save', 'params' => [], 'path' => '']], ['business_name' => ''])->assertHasErrors('business_name')
            ->assertSee('Masih ada yang perlu diperbaiki.')->assertDontSee('Pengaturan tersimpan.');
    }

    public function test_settings_input_is_validated(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(Settings::class)
            ->set('business_name', '')
            ->set('time_zone', 'Europe/London')
            ->set('tax_rate', '101')
            ->set('service_level', '80')
            ->set('min_margin', '1.234')
            ->set('owner_whatsapp', '0812')
            ->call('save')
            ->assertHasErrors(['business_name', 'time_zone', 'tax_rate', 'service_level', 'min_margin', 'owner_whatsapp']);

        $this->assertSame(0, ShopSetting::current()->tax_rate_bp);
    }

    public function test_deleting_the_last_row_on_the_last_page_shows_the_previous_page(): void
    {
        Product::factory()->count(26)->create();
        $last = Product::orderBy('name')->get()->last();

        Livewire::actingAs($this->owner)->test(Products::class)
            ->call('nextPage')->assertSee($last->name)
            ->call('remove', $last->id)
            ->assertDontSee('No products yet.')
            ->assertSee(Product::orderBy('name')->first()->name);
    }
}

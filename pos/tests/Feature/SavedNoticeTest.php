<?php

namespace Tests\Feature;

use App\Livewire\Categories;
use App\Livewire\Products;
use App\Livewire\Promos;
use App\Livewire\Staff;
use App\Livewire\Stock\Adjustments;
use App\Livewire\Stock\Receipts;
use App\Livewire\Suppliers;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promo;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Every form closes or empties after a save, so the page says that it was saved, once. */
class SavedNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->actingAs(User::factory()->owner()->create());
    }

    public function test_edited_rows_are_named_and_the_notice_is_gone_after_the_next_action(): void
    {
        $kasir = User::factory()->kasir()->create(['name' => 'Rina']);
        $category = Category::factory()->create(['name' => 'Sembako']);
        $supplier = Supplier::factory()->create(['name' => 'CV Sumber']);
        $product = Product::factory()->create(['name' => 'Gula Pasir']);
        $promo = Promo::factory()->create(['name' => 'Diskon Akhir Tahun']);
        $promoted = Product::factory()->create(['cost_price' => 1000]);
        $promoted->baseUnit()->update(['sell_price' => 5000]); // above cost after the promo: below it the page shows another notice
        $promo->products()->attach($promoted);

        foreach ([[Staff::class, $kasir], [Categories::class, $category], [Suppliers::class, $supplier], [Products::class, $product], [Promos::class, $promo]] as [$page, $row]) {
            Livewire::test($page)
                ->call('edit', $row->id)->assertDontSee($row->name.' tersimpan.')
                ->call('save')->assertHasNoErrors()->assertSee($row->name.' tersimpan.')
                ->call('edit', $row->id)->assertDontSee($row->name.' tersimpan.');
        }
    }

    public function test_a_refused_save_says_nothing_was_saved(): void
    {
        Livewire::test(Staff::class)->call('create')->set('name', 'Rina')->call('save')
            ->assertHasErrors('password')->assertDontSee('Rina tersimpan.');

        Category::factory()->create(['name' => 'Sembako']);
        Livewire::test(Categories::class)->call('create')->set('name', 'Sembako')->call('save')
            ->assertHasErrors('name')->assertDontSee('Sembako tersimpan.');
    }

    public function test_goods_received_and_an_adjustment_say_that_they_were_saved(): void
    {
        $product = Product::factory()->create();
        $unit = $product->units()->first();

        Livewire::test(Receipts::class)->set('supplier_id', Supplier::factory()->create()->id)
            ->set('lines.0', ['product_unit_id' => $unit->id, 'quantity' => 2, 'unit_cost' => 1000])
            ->call('save')->assertHasNoErrors()->assertSee('Barang masuk tersimpan.');

        Livewire::test(Adjustments::class)->set('product_id', $product->id)->set('direction', 'add')
            ->set('quantity', 1)->set('reason', 'Salah hitung')
            ->call('save')->assertHasNoErrors()->assertSee('Penyesuaian stok tersimpan.');
    }
}

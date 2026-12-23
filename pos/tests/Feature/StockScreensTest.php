<?php

namespace Tests\Feature;

use App\Livewire\Categories;
use App\Livewire\Suppliers;
use App\Models\Supplier;
use App\Livewire\Stock\Adjustments;
use App\Livewire\Stock\Receipts;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** REDESIGN.md 7.5, D13: goods in, adjustments and categories. */
class StockScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->actingAs($this->owner);
    }

    public function test_a_category_counts_its_active_products_and_only_an_unused_one_can_be_deleted(): void
    {
        $used = Category::factory()->create(['name' => 'Sembako']);
        Product::factory()->for($used)->create();
        Product::factory()->for($used)->create()->forceFill(['deactivated_at' => now()])->save();
        $retired = Category::factory()->create(['name' => 'Musiman']);
        Product::factory()->for($retired)->create()->forceFill(['deactivated_at' => now()])->save();
        $empty = Category::factory()->create(['name' => 'Kosong']);

        Livewire::test(Categories::class)
            ->assertViewHas('categories', fn ($list) => $list->pluck('active_count', 'name')->all() === ['Kosong' => 0, 'Musiman' => 0, 'Sembako' => 1])
            ->assertSeeHtml("confirmDelete({$empty->id})")
            // Inactive products still use their category, so it keeps no delete button.
            ->assertDontSeeHtml("confirmDelete({$retired->id})")
            ->assertDontSeeHtml("confirmDelete({$used->id})")
            // "0 produk" and no delete button: the row says why, once.
            ->assertSeeHtmlInOrder(['category-'.$retired->id, 'Masih dipakai produk nonaktif, tidak bisa dihapus']);
        $this->assertSame(1, substr_count(Livewire::test(Categories::class)->html(), 'Masih dipakai produk nonaktif'));
    }

    public function test_the_add_button_keeps_what_was_typed_on_a_wide_screen(): void
    {
        Livewire::test(Receipts::class)->set('lines.0.quantity', '7')->call('create')
            ->assertSet('lines.0.quantity', '7')->assertSet('showForm', true);
        Livewire::test(Adjustments::class)->set('quantity', '7')->call('create')->assertSet('quantity', '7');
        Livewire::test(Categories::class)->set('name', 'Sembako')->call('create')->assertSet('name', 'Sembako');
        Livewire::test(Suppliers::class)->set('name', 'CV Baru')->call('create')->assertSet('name', 'CV Baru');
    }

    public function test_the_add_button_after_an_edit_starts_an_empty_form(): void
    {
        $category = Category::factory()->create(['name' => 'Sembako']);

        Livewire::test(Categories::class)->call('edit', $category->id)->call('create')
            ->assertSet('editingId', null)->assertSet('name', '')->assertSet('showForm', true)
            ->set('name', 'Camilan')->call('save');

        $this->assertSame('Sembako', $category->fresh()->name);
        $this->assertDatabaseHas('categories', ['name' => 'Camilan']);
    }

    // D13: the list counts active products; a supplier that any product still uses has no delete button.
    public function test_a_supplier_counts_active_products_and_its_form_follows_the_category_rules(): void
    {
        $used = Supplier::factory()->create(['name' => 'Aktif']);
        Product::factory()->for($used)->create();
        Product::factory()->for($used)->create()->forceFill(['deactivated_at' => now()])->save();
        $retired = Supplier::factory()->create(['name' => 'Lama']);
        Product::factory()->for($retired)->create()->forceFill(['deactivated_at' => now()])->save();
        $empty = Supplier::factory()->create(['name' => 'Kosong']);
        $other = Supplier::factory()->create(['name' => 'Lain']);

        $this->assertSame(1, substr_count(Livewire::test(Suppliers::class)->html(), 'Masih dipakai produk nonaktif'));
        Livewire::test(Suppliers::class)
            ->assertViewHas('suppliers', fn ($list) => $list->pluck('active_count', 'name')->all() === ['Aktif' => 1, 'Kosong' => 0, 'Lain' => 0, 'Lama' => 0])
            ->assertSeeHtml("confirmDelete({$empty->id})")
            ->assertDontSeeHtml("confirmDelete({$used->id})")->assertDontSeeHtml("confirmDelete({$retired->id})")
            // "0 produk" and no delete button: the row of the one with only inactive products says why, once.
            ->assertSeeInOrder(['Lama', 'Masih dipakai produk nonaktif, tidak bisa dihapus'])
            ->assertSeeHtmlInOrder(['supplier-'.$retired->id, 'Masih dipakai produk nonaktif'])
            // "+" after an edit starts an empty form, not a rename.
            ->call('edit', $used->id)->call('create')->assertSet('editingId', null)->assertSet('name', '')->assertSet('min_order_qty', 1)
            // The delete sheet leaves the form beside it alone.
            ->call('edit', $used->id)->set('name', 'Aktif Jaya')
            ->call('confirmDelete', $other->id)->call('cancel')->assertSet('name', 'Aktif Jaya')
            ->call('confirmDelete', $other->id)->call('delete', $other->id)->assertSet('name', 'Aktif Jaya')->assertSet('editingId', $used->id)
            ->call('confirmDelete', $used->id)->call('delete', $used->id)->assertHasErrors('delete')->assertSet('name', 'Aktif Jaya')
            // Deleting the row in the form leaves nothing to save.
            ->call('edit', $empty->id)->call('delete', $empty->id)->assertSet('editingId', null)->assertSet('name', '');
    }

    public function test_the_delete_sheet_leaves_the_form_beside_it_alone(): void
    {
        $edited = Category::factory()->create(['name' => 'Sembako']);
        $other = Category::factory()->create();

        Livewire::test(Categories::class)->set('name', 'Camilan')
            ->call('confirmDelete', $other->id)->call('cancel')
            ->assertSet('confirmingId', null)->assertSet('name', 'Camilan');

        $page = Livewire::test(Categories::class)->call('edit', $edited->id)->set('name', 'Bahan pokok')
            ->call('confirmDelete', $other->id)->call('delete', $other->id)
            ->assertSet('confirmingId', null)->assertSet('name', 'Bahan pokok')->assertSet('editingId', $edited->id);
        $this->assertModelMissing($other);

        // Deleting the row in the form leaves nothing to save.
        $page->call('confirmDelete', $edited->id)->call('delete', $edited->id)
            ->assertSet('name', '')->assertSet('editingId', null)->assertSet('showForm', false);
    }

    public function test_other_without_a_note_says_so_at_the_note_and_no_negative_stock_is_shown(): void
    {
        $product = Product::factory()->create();

        Livewire::test(Adjustments::class)->set('product_id', $product->id)->set('quantity', '3')->set('chip', 'other')
            ->call('save')->assertHasErrors(['note' => 'required'])->assertSee(__('Write a note for "Lainnya".'))
            ->set('direction', 'remove')->assertSee(__('More than the stock on hand.'))->assertDontSee(__('Stock after:'));
    }

    public function test_the_reason_chips_fill_the_reason_as_one_text(): void
    {
        $product = Product::factory()->create();
        $form = fn () => Livewire::test(Adjustments::class)->set('product_id', $product->id)->set('quantity', '3');

        $form()->set('chip', 'damaged')->assertSet('reason', 'Rusak')->call('save')->assertHasNoErrors()->assertSet('chip', '');
        $form()->set('note', 'bungkus sobek')->set('chip', 'damaged')->assertSet('reason', 'Rusak · bungkus sobek');
        // "Lainnya" says nothing by itself: it needs a note.
        $form()->set('chip', 'other')->call('save')->assertHasErrors(['reason' => 'required'])
            ->set('note', 'salah hitung')->call('save')->assertHasNoErrors();
        $form()->set('chip', 'bogus')->call('save')->assertHasErrors(['reason' => 'required']);

        $this->assertSame(['Rusak', 'Lainnya · salah hitung'], StockMovement::orderBy('id')->pluck('reason')->all());
    }

    public function test_the_receipt_form_shows_subtotals_and_a_total_of_whole_numbers_only(): void
    {
        $product = Product::factory()->create();
        $dus = ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => 40]);

        Livewire::test(Receipts::class)
            ->set('lines.0.product_unit_id', $dus->id)->set('lines.0.quantity', '2')->set('lines.0.unit_cost', '324000')
            ->call('addLine')
            ->set('lines.1.product_unit_id', $product->baseUnit()->id)->set('lines.1.quantity', '1.5')->set('lines.1.unit_cost', '1000')
            ->assertViewHas('subtotals', [648000, null])
            ->assertSee(__('Total · :count lines', ['count' => 1]))
            ->assertSee('Rp648.000');
    }

    public function test_the_form_is_on_the_page_from_the_start_and_hidden_on_phones_until_opened(): void
    {
        foreach ([Receipts::class, Adjustments::class, Categories::class, Suppliers::class] as $screen) {
            $form = fn (string $html) => preg_match('/<form[^>]*data-list-form[^>]*>/', $html, $tag) ? $tag[0] : null;

            $page = Livewire::test($screen);
            $this->assertStringContainsString('max-lg:hidden', $form($page->html()), $screen);
            $this->assertStringNotContainsString('max-lg:hidden', $form($page->call('create')->html()), $screen);
            $this->assertStringContainsString('max-lg:hidden', $form($page->call('cancel')->html()), $screen);
        }
    }
}

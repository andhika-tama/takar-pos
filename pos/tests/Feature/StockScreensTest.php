<?php

namespace Tests\Feature;

use App\Livewire\Categories;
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
            ->assertDontSeeHtml("confirmDelete({$used->id})");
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
        foreach ([Receipts::class, Adjustments::class, Categories::class] as $screen) {
            $form = fn (string $html) => preg_match('/<form[^>]*data-list-form[^>]*>/', $html, $tag) ? $tag[0] : null;

            $page = Livewire::test($screen);
            $this->assertStringContainsString('max-lg:hidden', $form($page->html()), $screen);
            $this->assertStringNotContainsString('max-lg:hidden', $form($page->call('create')->html()), $screen);
            $this->assertStringContainsString('max-lg:hidden', $form($page->call('cancel')->html()), $screen);
        }
    }
}

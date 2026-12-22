<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\CorrectSale;
use App\Livewire\Products;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\ShopSetting;
use App\Models\User;
use App\Support\MarginGuard;
use App\Support\RecentSales;
use App\Support\StockFilter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** REDESIGN.md 7.5, D3, D8, D9, D10: the product list's filters, stock value and weekly sales. */
class ProductListTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->actingAs($this->owner);
    }

    /** @return list<string> the names the list shows */
    private function listed(string $filter, string $search = ''): array
    {
        return Livewire::test(Products::class)->set('search', $search)->set('filter', $filter)
            ->viewData('products')->pluck('name')->all();
    }

    private function product(string $name, int $stock = 0, array $attributes = [], int $price = 1000): Product
    {
        $product = Product::factory()->create(['name' => $name, 'cost_price' => 500, ...$attributes]);
        $product->baseUnit()->update(['sell_price' => $price]);
        if ($stock > 0) {
            app(AdjustStock::class)->handle($product, $stock, 'Stok awal', $this->owner);
        }

        return $product->refresh();
    }

    public function test_the_filters_split_the_list_and_count_each(): void
    {
        $this->product('Cukup', 20);
        $this->product('Menipis', 5);
        $this->product('Habis');
        $gone = $this->product('Berhenti', 3);
        $gone->forceFill(['deactivated_at' => now()])->save();

        $this->assertSame(['Cukup', 'Habis', 'Menipis'], $this->listed(''));
        $this->assertSame(['Menipis'], $this->listed('menipis'));
        $this->assertSame(['Habis'], $this->listed('habis'));
        $this->assertSame(['Habis', 'Menipis'], $this->listed('perlu'));
        $this->assertSame(['Berhenti'], $this->listed('nonaktif'));
        $this->assertSame(['Cukup', 'Habis', 'Menipis'], $this->listed('bogus'));
        // CAT-6: searching or scanning without a filter still finds an inactive product.
        $this->assertSame(['Berhenti'], $this->listed('', 'berhenti'));

        $this->assertSame(['' => 3, 'perlu' => 2, 'menipis' => 1, 'habis' => 1, 'margin' => 0, 'promo' => 0, 'nonaktif' => 1],
            Livewire::test(Products::class)->viewData('counts'));
    }

    public function test_the_promo_filter_holds_active_products_with_a_promo_in_force_now(): void
    {
        $direct = $this->product('Langsung');
        $byCategory = $this->product('Lewat kategori');
        $ended = $this->product('Sudah lewat');
        $gone = $this->product('Nonaktif');
        $this->product('Tanpa promo');

        $running = Promo::factory()->create();
        $running->products()->attach([$direct->id, $gone->id]);
        $running->categories()->attach($byCategory->category_id);
        Promo::factory()->create(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()])->products()->attach($ended);
        $gone->forceFill(['deactivated_at' => now()])->save();

        $this->assertSame(['Langsung', 'Lewat kategori'], $this->listed('promo'));
    }

    public function test_the_margin_filter_matches_the_margin_guard(): void
    {
        ShopSetting::current()->update(['min_margin_bp' => 1000]); // cost 900 needs a price of 1000
        $this->product('Pas batas', attributes: ['cost_price' => 900], price: 1000);
        $this->product('Di bawah', attributes: ['cost_price' => 901], price: 1000);
        $this->product('Di atas', attributes: ['cost_price' => 899], price: 1000);
        $this->product('Tanpa harga', attributes: ['cost_price' => 900], price: 0);
        $this->product('Rugi', attributes: ['cost_price' => 1500], price: 1000);
        $dusLow = $this->product('Dus rendah', attributes: ['cost_price' => 900], price: 1100);
        ProductUnit::factory()->for($dusLow)->create(['name' => 'dus', 'factor' => 10, 'sell_price' => 9999]);
        $dusOff = $this->product('Dus mati', attributes: ['cost_price' => 900], price: 1100);
        ProductUnit::factory()->for($dusOff)->create(['name' => 'dus', 'factor' => 10, 'sell_price' => 9000])
            ->forceFill(['deactivated_at' => now()])->save();

        foreach ([1000, 0, 10000] as $minimum) {
            ShopSetting::current()->update(['min_margin_bp' => $minimum]);
            $guard = Product::with('units')->orderBy('name')->get()
                ->filter(fn (Product $product) => MarginGuard::check($product) !== [])->pluck('name')->values()->all();

            $this->assertSame($guard, $this->listed('margin'), "minimum $minimum");
        }

        ShopSetting::current()->update(['min_margin_bp' => 1000]);
        $this->assertSame(['Di bawah', 'Dus rendah', 'Rugi'], $this->listed('margin'));
    }

    public function test_the_stock_value_is_on_hand_at_cost_of_active_products(): void
    {
        $this->product('A', 3, ['cost_price' => 1000]);
        $sold = $this->product('B', 10, ['cost_price' => 200], price: 500);
        $this->product('C', 5, ['cost_price' => 9999])->forceFill(['deactivated_at' => now()])->save();
        $sale = $this->sell($this->owner, [[$sold->baseUnit(), 4]]);
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $this->assertSame(3 * 1000 + 7 * 200, StockFilter::value()); // 10 - 4 + 1 back
        Livewire::test(Products::class)->assertSee('2 produk aktif · nilai stok (modal) Rp4.400');
    }

    public function test_weekly_sales_are_net_base_units_of_the_last_four_full_weeks(): void
    {
        $monday = CarbonImmutable::parse('2026-12-21 00:00', 'Asia/Jakarta');
        $this->travelTo($monday->subWeeks(5));
        $product = $this->product('Indomie', 1000, price: 100);
        $dus = ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => 40, 'sell_price' => 4000]);
        $unused = $this->product('Tidak laku');
        $sellAt = function (CarbonImmutable $at, ProductUnit $unit, int $quantity) {
            $this->travelTo($at);

            return $this->sell($this->owner, [[$unit, $quantity]]);
        };

        $sellAt($monday->subWeeks(4)->subSecond(), $product->baseUnit(), 7); // before the window
        $sellAt($monday->subWeeks(4), $product->baseUnit(), 10);
        app(CorrectSale::class)->void($sellAt($monday->subWeeks(2), $product->baseUnit(), 30), 'Salah input', $this->owner);
        $returned = $sellAt($monday->subWeek(), $dus, 3);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);
        $sellAt($monday->subSecond(), $product->baseUnit(), 12);
        $sellAt($monday, $product->baseUnit(), 9); // the running week
        $this->travelTo($monday->addDays(2));

        // (10 + 2 dus × 40 + 12) / 4 = 25,5, rounded half up.
        $this->assertSame([$product->id => 26], RecentSales::perWeek([$product->id, $unused->id]));
        $this->assertSame([], RecentSales::perWeek([]));
        $this->assertSame([$product->id => 26], Livewire::test(Products::class)->viewData('weekly'));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_rows(): void
    {
        $queries = function (int $products): int {
            foreach (range(Product::count() + 1, $products) as $i) {
                $product = $this->product("Barang $i", 1, price: 550); // below the margin and running low
                ProductUnit::factory()->for($product)->create(['factor' => 10]);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(Products::class);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $five = $queries(5);
        $this->assertSame($five, $queries(25));
    }

    public function test_the_home_notice_opens_the_filter_that_holds_what_it_counts(): void
    {
        $this->product('Habis');
        $this->product('Menipis', 2);

        $this->get('/')->assertSee('href="'.route('products', ['filter' => 'perlu']).'"', false);
    }

    /** @return list<Product> 26 products in name order: one more than a page */
    private function twoPages(int $stock, array $attributes = []): array
    {
        return array_map(fn (int $i) => $this->product(sprintf('Barang %02d', $i), $stock, $attributes), range(1, 26));
    }

    public function test_deactivating_the_only_row_of_the_last_page_shows_the_new_last_page(): void
    {
        $last = $this->twoPages(1)[25]; // it has a stock movement, so it is deactivated, not deleted

        $page = Livewire::test(Products::class)->call('nextPage')->call('edit', $last->id)->call('remove', $last->id);

        $this->assertNotNull($last->refresh()->deactivated_at);
        $this->assertSame([1, 25], [$page->viewData('products')->currentPage(), $page->viewData('products')->count()]);
    }

    public function test_saving_the_only_row_of_the_last_page_out_of_the_filter_shows_the_new_last_page(): void
    {
        $last = $this->twoPages(1)[25]; // at or below the threshold of 5

        $page = Livewire::test(Products::class)->set('filter', 'menipis')->call('nextPage')
            ->call('edit', $last->id)->set('low_stock_threshold', '0')->call('save')->assertHasNoErrors();

        $this->assertSame([1, 25], [$page->viewData('products')->currentPage(), $page->viewData('products')->count()]);
    }

    public function test_both_back_links_close_the_form_and_keep_search_filter_and_page(): void
    {
        $product = $this->twoPages(1)[25];

        $page = Livewire::test(Products::class)->set('search', 'barang')->set('filter', 'menipis')->call('nextPage')->call('edit', $product->id);
        $this->assertSame(2, substr_count($page->html(), 'wire:click.prevent="cancel"'));

        $page->call('cancel')->assertSet('search', 'barang')->assertSet('filter', 'menipis')
            ->assertDispatched('product-form-closed', id: $product->id);
        $this->assertSame(2, $page->viewData('products')->currentPage());
    }

    public function test_an_address_opens_one_products_form_and_leaving_it_clears_the_address(): void
    {
        $product = $this->product('Teh');

        Livewire::withQueryParams(['edit' => (string) $product->id])->test(Products::class)
            ->assertSet('showForm', true)->assertSet('editingId', $product->id)->assertSet('open', (string) $product->id)
            ->call('cancel')->assertSet('showForm', false)->assertSet('open', '');

        $this->get('/products?edit='.$product->id)->assertOk()->assertSee('id="product-form"', false);
        foreach (['999999', 'abc', '-1', '1.5', '99999999999999999999', ''] as $bad) {
            $this->get('/products?edit='.$bad)->assertOk()->assertDontSee('id="product-form"', false);
        }
        $this->get('/products?edit[]='.$product->id)->assertOk()->assertDontSee('id="product-form"', false);

        $this->actingAs(User::factory()->kasir()->create())->get('/products?edit='.$product->id)->assertForbidden();
    }

    public function test_the_deactivation_confirmation_says_that_unsaved_changes_are_lost(): void
    {
        $product = $this->product('Teh', 1);

        Livewire::test(Products::class)->call('edit', $product->id)->call('confirmRemove', $product->id)
            ->assertSee(__('The form closes and changes you have not saved are lost.'));
    }

    public function test_each_row_opens_the_product(): void
    {
        $product = $this->product('Teh', 2);
        Product::factory()->for(Category::factory())->create();

        Livewire::test(Products::class)->assertSeeHtml('wire:click="edit('.$product->id.')"');
    }
}

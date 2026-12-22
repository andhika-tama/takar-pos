<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\ReceiveStock;
use App\Livewire\Products;
use App\Livewire\Stock\Adjustments;
use App\Livewire\Stock\Movements;
use App\Livewire\Stock\Receipts;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** CAT-2, CAT-6: Owner product and stock screens search by name, category and barcode, and take scans. */
class BarcodeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Product $indomie;

    private ProductUnit $dus;

    private Product $teh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->actingAs($this->owner);
        $this->indomie = Product::factory()->for(Category::factory()->create(['name' => 'Sembako']))->create(['name' => 'Indomie Goreng']);
        $this->indomie->baseUnit()->update(['barcode' => '8991001']);
        $this->dus = ProductUnit::factory()->for($this->indomie)->create(['name' => 'dus', 'factor' => 40, 'barcode' => '8991040']);
        $this->teh = Product::factory()->for(Category::factory()->create(['name' => 'Minuman']))->create(['name' => 'Teh Botol']);
    }

    public function test_the_products_list_searches_name_category_and_barcode_in_any_case(): void
    {
        foreach (['indo', 'GORENG', 'sembako', '8991', '8991040'] as $term) {
            Livewire::test(Products::class)->set('search', $term)
                ->assertSee('Indomie Goreng')->assertDontSee('Teh Botol');
        }

        Livewire::test(Products::class)->set('search', 'minum')->assertSee('Teh Botol')->assertDontSee('Indomie Goreng');
        Livewire::test(Products::class)->set('search', '991')->assertDontSee('Indomie Goreng'); // barcode: prefix only
        Livewire::test(Products::class)->set('search', '%')->assertDontSee('Indomie Goreng')->assertDontSee('Teh Botol') // no wildcards
            ->assertSee(__('No product matches. Check the spelling, or scan its barcode.'));
    }

    public function test_the_search_input_is_validated_on_the_server(): void
    {
        Livewire::test(Products::class)->set('search', str_repeat('a', 65))
            ->assertHasErrors(['search' => 'max'])->assertSet('search', '')->assertSee('Teh Botol');
        Livewire::test(Products::class)->set('search', ['indo'])
            ->assertHasErrors(['search' => 'string'])->assertSet('search', '');
    }

    public function test_a_null_search_does_not_break_the_screens(): void
    {
        Livewire::test(Products::class)->set('search', null)->assertOk()->assertSee('Teh Botol');
        Livewire::test(Movements::class)->set('search', null)->assertOk();
    }

    public function test_the_products_list_is_paged(): void
    {
        Product::factory()->count(24)->sequence(fn ($s) => ['name' => sprintf('Barang %02d', $s->index)])->create();

        Livewire::test(Products::class)
            ->assertSee(__('Page :page of :last', ['page' => 1, 'last' => 2]))
            ->assertDontSee('Teh Botol')
            ->call('nextPage')
            ->assertSee('Teh Botol')
            ->set('search', 'teh')
            ->assertSee('Teh Botol') // a new search starts at page 1
            ->call('edit', $this->teh->id)->call('cancel')
            ->assertSet('search', 'teh'); // closing the form keeps the search
    }

    public function test_the_product_form_barcode_still_validates(): void
    {
        $form = fn () => Livewire::test(Products::class)->call('edit', $this->teh->id);

        $form()->set('units.0.barcode', '8991040')->call('save')->assertHasErrors(['units.0.barcode' => 'unique']);
        $form()->set('units.0.barcode', str_repeat('7', 33))->call('save')->assertHasErrors(['units.0.barcode' => 'max']);
        $form()->set('units.0.barcode', '8992002')->call('save')->assertHasNoErrors();
        $this->assertSame('8992002', $this->teh->baseUnit()->barcode);
    }

    public function test_every_screen_mounts_the_product_picker_and_the_form_barcode_field_takes_scans(): void
    {
        $picker = 'x-data="productPicker"';

        Livewire::test(Products::class)->assertSeeHtml($picker)
            ->call('create')->assertSeeHtml('data-scan="fill"');
        // Their forms are on the page from the start (a wide screen); phones keep them hidden until opened.
        Livewire::test(Receipts::class)->assertSeeHtml($picker);
        Livewire::test(Adjustments::class)->assertSeeHtml($picker);
        Livewire::test(Movements::class)->assertSeeHtml($picker);
    }

    public function test_the_stock_screens_product_choice_is_searchable(): void
    {
        Livewire::test(Receipts::class)->call('create')->set('search', 'minum')
            ->assertSee('Teh Botol')->assertDontSee('Indomie Goreng');
        Livewire::test(Adjustments::class)->call('create')->set('search', '8991040')
            ->assertSee('Indomie Goreng')->assertDontSee('Teh Botol');
        Livewire::test(Movements::class)->set('search', 'teh')
            ->assertSee('Teh Botol')->assertDontSee('Indomie Goreng');

        // A chosen product stays in the list while the search looks elsewhere.
        Livewire::test(Movements::class)->set('product_id', $this->indomie->id)->set('search', 'teh')
            ->assertSee('Teh Botol')->assertSee('Indomie Goreng');
    }

    public function test_a_scan_on_goods_received_chooses_the_unit_and_a_second_scan_adds_one(): void
    {
        Livewire::test(Receipts::class)->call('create')
            ->call('scanned', '8991040')
            ->assertSet('lines.0.product_unit_id', $this->dus->id)
            ->assertSet('search', '8991040')
            ->call('scanned', '8991040')
            ->assertSet('lines.0.quantity', 2)
            ->call('scanned', '8991001')
            ->assertSet('lines.1.product_unit_id', $this->indomie->baseUnit()->id)
            ->assertCount('lines', 2);
    }

    public function test_a_scan_chooses_the_product_on_adjustments_and_history_even_when_inactive(): void
    {
        Livewire::test(Adjustments::class)->call('create')->call('scanned', '8991040')->assertSet('product_id', $this->indomie->id);

        $this->indomie->forceFill(['deactivated_at' => now()])->save();
        $this->dus->forceFill(['deactivated_at' => now()])->save();
        Livewire::test(Movements::class)->call('scanned', '8991040')->assertSet('product_id', $this->indomie->id)->assertHasNoErrors();

        Livewire::test(Receipts::class)->call('create')->call('scanned', '8991040')
            ->assertSet('lines.0.product_unit_id', '')->assertSee(__('Product is inactive'));
    }

    public function test_an_unknown_barcode_says_so_and_changes_nothing(): void
    {
        $message = __('Barcode :code is not registered', ['code' => '0000999']);

        Livewire::test(Products::class)->call('scanned', '0000999')->assertSee($message)->assertSeeHtml('role="alert"');
        Livewire::test(Receipts::class)->call('create')->call('scanned', '0000999')->assertSee($message)->assertSet('lines.0.product_unit_id', '');
        Livewire::test(Adjustments::class)->call('create')->call('scanned', '0000999')->assertSee($message)->assertSet('product_id', '');
        Livewire::test(Movements::class)->call('scanned', '0000999')->assertSee($message)->assertSet('product_id', '');
    }

    public function test_a_scan_on_the_products_list_finds_the_product(): void
    {
        Livewire::test(Products::class)->call('scanned', '8991040')
            ->assertSet('search', '8991040')->assertSee('Indomie Goreng')->assertDontSee('Teh Botol')->assertHasNoErrors();
    }

    public function test_list_screens_show_the_list_and_open_the_form_only_from_an_action(): void
    {
        app(AdjustStock::class)->handle($this->teh, 5, 'Stok awal', $this->owner);
        app(ReceiveStock::class)->handle(Supplier::factory()->create(['name' => 'CV Maju Jaya']),
            [['product_unit_id' => $this->dus->id, 'quantity' => 1, 'unit_cost' => 50000]], $this->owner);

        $screens = [
            [Receipts::class, 'CV Maju Jaya', 'lines.0.product_unit_id'],
            [Adjustments::class, 'Stok awal', 'name="product_id"'],
        ];
        // REDESIGN.md 5: the form is on the page without create() for a wide screen; `max-lg:hidden` hides it on phones.
        $form = fn (string $html) => preg_match('/<form[^>]*data-list-form[^>]*>/', $html, $tag) ? $tag[0] : null;

        foreach ($screens as [$screen, $listed, $formField]) {
            $page = Livewire::test($screen)
                ->assertSee($listed)
                ->assertDontSeeHtml('role="dialog"')
                ->assertSeeHtml($formField);
            $html = $page->html();
            $this->assertStringContainsString('max-lg:hidden', $form($html), $screen);
            $this->assertStringNotContainsString('max-lg:hidden', $form($page->call('create')->assertSee($listed)->html()), $screen);

            // The action that opens the form leads the page, in focus order as on screen.
            $this->assertLessThan(strpos($html, e($listed)), strpos($html, 'wire:click="create"'), $screen);
        }
    }

    /** REDESIGN.md 7.5: the product form replaces the list, so it is no dialog. */
    public function test_the_product_form_replaces_the_list_only_from_an_action(): void
    {
        $html = Livewire::test(Products::class)
            ->assertSee('Teh Botol')
            ->assertDontSeeHtml('role="dialog"')
            ->assertDontSeeHtml('units.0.barcode')
            ->html();
        $this->assertLessThan(strpos($html, 'Teh Botol'), strpos($html, 'wire:click="create"'));

        Livewire::test(Products::class)->call('create')
            ->assertDontSeeHtml('role="dialog"')
            ->assertSeeHtml('units.0.barcode')
            ->assertDontSee('Teh Botol');
    }

    public function test_a_kasir_cannot_search_or_scan_on_owner_screens(): void
    {
        $kasir = User::factory()->kasir()->create();

        foreach ([Products::class, Receipts::class, Adjustments::class, Movements::class] as $screen) {
            Livewire::actingAs($this->owner)->test($screen)->call('scanned', '8991040')->assertOk()->assertHasNoErrors();
            Livewire::actingAs($this->owner)->test($screen)->set('search', 'indo')->assertOk()->assertHasNoErrors();

            foreach ([fn ($page) => $page->call('scanned', '8991040'), fn ($page) => $page->set('search', 'indo')] as $action) {
                $page = Livewire::actingAs($this->owner)->test($screen);
                $this->actingAs($kasir);
                $action($page)->assertForbidden();
            }

            Livewire::actingAs($kasir)->test($screen)->assertForbidden();
        }
    }
}

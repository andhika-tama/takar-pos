<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Livewire\Promos;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** PROMO-1..PROMO-3: the Owner schedules promos; saving refuses overlaps and nominal discounts above a unit's price. */
class PromoTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
    }

    public function test_the_owner_creates_a_promo_in_the_shop_time_zone(): void
    {
        ShopSetting::current()->update(['time_zone' => 'Asia/Makassar']);
        $teh = $this->product('Teh Pucuk', 3000);
        $snack = Category::factory()->create(['name' => 'Snack']);

        $this->form(['discount_value' => '12,5', 'product_ids' => [$teh->id], 'category_ids' => [$snack->id]])
            ->assertHasNoErrors();

        $promo = Promo::sole();
        $this->assertSame(['Promo Gajian', 'percent', 1250], [$promo->name, $promo->discount_type, $promo->discount_value]);
        $this->assertTrue($promo->starts_at->eq(CarbonImmutable::parse('2026-12-20 08:00', 'Asia/Makassar')));
        $this->assertTrue($promo->ends_at->eq(CarbonImmutable::parse('2026-12-27 21:00', 'Asia/Makassar')));
        $this->assertSame([$teh->id], $promo->products->modelKeys());
        $this->assertSame([$snack->id], $promo->categories->modelKeys());
        $this->assertSame($this->owner->id, $promo->created_by);
        $this->assertTrue(DB::table('audit_entries')->where('action', 'promo.created')->exists()); // ACC-6
    }

    public function test_an_overlap_is_refused_naming_the_product_and_the_promo(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $this->promo('Promo Lama', '2026-12-18 00:00', '2026-12-22 00:00', products: [$teh]);

        $component = $this->form(['product_ids' => [$teh->id]])->assertHasErrors('coverage');

        $this->assertSame(__(':product is already in the promo :promo at that time.', ['product' => 'Teh Pucuk', 'promo' => 'Promo Lama']),
            $component->errors()->first('coverage'));
        $this->assertSame(1, Promo::count());
    }

    public function test_an_overlap_through_a_category_is_refused_either_way(): void
    {
        $minuman = Category::factory()->create(['name' => 'Minuman']);
        $teh = $this->product('Teh Pucuk', 3000, $minuman);
        $this->promo('Promo Minuman', '2026-12-18 00:00', '2026-12-22 00:00', categories: [$minuman]);

        // The new promo names the product; the old one covers it through its category.
        $component = $this->form(['product_ids' => [$teh->id]])->assertHasErrors('coverage');
        $this->assertSame(__(':product is already in the promo :promo at that time.', ['product' => 'Teh Pucuk', 'promo' => 'Promo Minuman']),
            $component->errors()->first('coverage'));

        // The new promo names the category; the old one covers a product in it directly.
        Promo::query()->delete();
        $this->promo('Promo Teh', '2026-12-18 00:00', '2026-12-22 00:00', products: [$teh]);
        $component = $this->form(['category_ids' => [$minuman->id]])->assertHasErrors('coverage');
        $this->assertSame(__(':product is already in the promo :promo at that time.', ['product' => 'Teh Pucuk', 'promo' => 'Promo Teh']),
            $component->errors()->first('coverage'));
    }

    public function test_a_promo_may_start_when_another_ends(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $this->promo('Promo Lama', '2026-12-15 00:00', '2026-12-20 08:00', products: [$teh]);

        $this->form(['product_ids' => [$teh->id]])->assertHasNoErrors();

        $this->assertSame(2, Promo::count());
    }

    public function test_a_nominal_discount_above_the_lowest_price_per_base_unit_is_refused(): void
    {
        $indomie = $this->product('Indomie Goreng', 3000);
        ProductUnit::factory()->for($indomie)->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 60000]); // Rp2.500 per pcs

        $component = $this->form(['discount_type' => 'nominal', 'discount_value' => '2501', 'product_ids' => [$indomie->id]])
            ->assertHasErrors('discount_value');
        $this->assertSame(__('The discount is above :price, the price per :base of :product (:unit).', [
            'price' => 'Rp2.500', 'base' => 'pcs', 'product' => 'Indomie Goreng', 'unit' => 'dus',
        ]), $component->errors()->first('discount_value'));
        $this->assertSame(0, Promo::count());

        $this->form(['discount_type' => 'nominal', 'discount_value' => '2500', 'product_ids' => [$indomie->id]])->assertHasNoErrors();
        $this->assertSame(2500, Promo::sole()->discount_value);
    }

    public function test_a_promo_price_below_cost_warns_but_saves(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $teh->update(['cost_price' => 2800]);
        $kopi = $this->product('Kopi Kapal Api', 2000);
        $kopi->update(['cost_price' => 1000]);

        $this->form(['discount_value' => '10', 'product_ids' => [$teh->id, $kopi->id]])
            ->assertHasNoErrors()
            ->assertSee(__('Promo saved. The promo price is below cost for: :products.', ['products' => 'Teh Pucuk']));

        $this->assertSame(1, Promo::count());
    }

    public function test_after_the_start_only_the_end_can_change(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $promo = $this->promo('Promo Jalan', '2026-12-12 08:00', '2026-12-14 21:00', products: [$teh]);

        Livewire::actingAs($this->owner)->test(Promos::class)
            ->call('edit', $promo->id)
            ->set('discount_value', '50')
            ->call('save')
            ->assertHasErrors('promo');
        $this->assertSame(1000, $promo->refresh()->discount_value);

        Livewire::actingAs($this->owner)->test(Promos::class)
            ->call('edit', $promo->id)
            ->set('ends_at', '2026-12-16T21:00')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertTrue($promo->refresh()->ends_at->eq(CarbonImmutable::parse('2026-12-16 21:00', 'Asia/Jakarta')));
        $this->assertSame(1000, $promo->discount_value);
    }

    public function test_before_the_start_every_field_can_change(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $kopi = $this->product('Kopi Kapal Api', 2000);
        $promo = $this->promo('Promo Nanti', '2026-12-20 08:00', '2026-12-27 21:00', products: [$teh]);

        Livewire::actingAs($this->owner)->test(Promos::class)
            ->call('edit', $promo->id)
            ->set('name', 'Promo Akhir Tahun')
            ->set('discount_value', '20')
            ->set('starts_at', '2026-12-21T08:00')
            ->set('product_ids', [$kopi->id])
            ->call('save')
            ->assertHasNoErrors();

        $promo->refresh();
        $this->assertSame(['Promo Akhir Tahun', 2000, [$kopi->id]], [$promo->name, $promo->discount_value, $promo->products->modelKeys()]);
        $this->assertTrue($promo->starts_at->eq(CarbonImmutable::parse('2026-12-21 08:00', 'Asia/Jakarta')));
    }

    public function test_a_running_promo_is_ended_early(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $promo = $this->promo('Promo Jalan', '2026-12-12 08:00', '2026-12-14 21:00', products: [$teh]);

        Livewire::actingAs($this->owner)->test(Promos::class)->call('end', $promo->id)->assertHasNoErrors();

        $this->assertTrue($promo->refresh()->ends_at->eq(now()));
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'promo.updated')->count());
    }

    public function test_a_promo_with_sales_is_not_deleted(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        StockMovement::record($teh, 10, 'adjustment', $this->owner, 'Stok awal');
        $sold = $this->promo('Promo Jalan', '2026-12-12 08:00', '2026-12-14 21:00', products: [$teh]);
        $this->sell(User::factory()->kasir()->create(), [[$teh->baseUnit(), 1]]);
        $unsold = $this->promo('Promo Nanti', '2026-12-20 08:00', '2026-12-27 21:00', products: [$teh]);

        $component = Livewire::actingAs($this->owner)->test(Promos::class)->call('delete', $sold->id)->assertHasErrors('promo');
        $this->assertSame(__(':name has started, so it cannot be deleted, only ended.', ['name' => 'Promo Jalan']), $component->errors()->first('promo'));
        $this->assertModelExists($sold);

        Livewire::actingAs($this->owner)->test(Promos::class)->call('delete', $unsold->id)->assertHasNoErrors();
        $this->assertModelMissing($unsold);
    }

    public function test_a_promo_that_has_started_is_not_deleted_even_without_sales(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $running = $this->promo('Promo Jalan', '2026-12-12 08:00', '2026-12-14 21:00', products: [$teh]);
        $ended = $this->promo('Promo Usai', '2026-12-01 08:00', '2026-12-02 21:00', products: [$teh]);
        $later = $this->promo('Promo Nanti', '2026-12-20 08:00', '2026-12-27 21:00', products: [$teh]);
        $page = Livewire::actingAs($this->owner)->test(Promos::class)
            ->assertDontSeeHtml("confirmDelete({$running->id})")->assertDontSeeHtml("confirmDelete({$ended->id})")
            ->assertSeeHtml("confirmDelete({$later->id})")->assertSeeHtml("confirmEnd({$running->id})");

        foreach ([$running, $ended] as $promo) {
            $page->call('delete', $promo->id)->assertHasErrors('promo');
            $this->assertSame(__(':name has started, so it cannot be deleted, only ended.', ['name' => $promo->name]), $page->errors()->first('promo'));
            $this->assertModelExists($promo);
        }

        // It starts while the question is open.
        $page->call('confirmDelete', $later->id);
        $this->travelTo($later->starts_at);
        $page->call('delete', $later->id)->assertHasErrors('promo');
        $this->assertModelExists($later);
    }

    public function test_a_promo_needs_coverage_and_valid_input(): void
    {
        $this->form(['product_ids' => []])->assertHasErrors('coverage');

        $this->form(['discount_value' => '101', 'ends_at' => '2026-12-19T08:00', 'product_ids' => [$this->product('Teh', 3000)->id]])
            ->assertHasErrors(['discount_value', 'ends_at']);

        $this->assertSame(0, Promo::count());
    }

    public function test_the_page_lists_promos_for_the_owner(): void
    {
        $this->promo('Promo Gajian', '2026-12-12 08:00', '2026-12-14 21:00', products: [$this->product('Teh', 3000)]);

        $this->actingAs($this->owner)->get('/promos')->assertOk()->assertSee('Promo Gajian')->assertSee(__('Running'));
        $this->actingAs(User::factory()->kasir()->create())->get('/promos')->assertForbidden();
    }

    public function test_a_voided_or_returned_sale_still_keeps_its_promo_from_being_deleted(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $kopi = $this->product('Kopi Kapal Api', 2000);
        foreach ([$teh, $kopi] as $product) {
            StockMovement::record($product, 10, 'adjustment', $this->owner, 'Stok awal');
        }
        $voided = $this->promo('Promo Batal', '2026-12-12 08:00', '2026-12-14 21:00', products: [$teh]);
        $returned = $this->promo('Promo Retur', '2026-12-12 08:00', '2026-12-14 21:00', products: [$kopi]);
        $kasir = User::factory()->kasir()->create();
        app(CorrectSale::class)->void($this->sell($kasir, [[$teh->baseUnit(), 1]]), 'Salah ketik', $this->owner);
        $sale = $this->sell($kasir, [[$kopi->baseUnit(), 1]]);
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        foreach ([$voided, $returned] as $promo) {
            Livewire::actingAs($this->owner)->test(Promos::class)
                ->assertDontSeeHtml("confirmDelete({$promo->id})")
                ->call('delete', $promo->id)->assertHasErrors('promo');
            $this->assertModelExists($promo);
        }
    }

    public function test_the_preview_prices_each_covered_product_per_base_unit_with_its_margin_before_and_after(): void
    {
        $snack = Category::factory()->create();
        $teh = $this->product('Teh Pucuk', 3000);
        $teh->update(['cost_price' => 2000]);
        $chiki = $this->product('Chiki', 2000, $snack);
        $chiki->update(['cost_price' => 1000]);
        $off = $this->product('Basreng', 2000, $snack);
        $off->forceFill(['deactivated_at' => now()])->save();

        $preview = $this->preview(['discount_value' => '10', 'product_ids' => [$teh->id], 'category_ids' => [$snack->id]]);
        $this->assertSame([
            ['name' => 'Chiki', 'base' => 'pcs', 'before' => 2000, 'after' => 1800, 'marginBefore' => 5000, 'marginAfter' => 4444],
            ['name' => 'Teh Pucuk', 'base' => 'pcs', 'before' => 3000, 'after' => 2700, 'marginBefore' => 3333, 'marginAfter' => 2592],
        ], $preview['rows']);
        $this->assertSame([[], []], [$preview['belowCost'], $preview['belowMargin']]);

        // Nominal is per base unit.
        $preview = $this->preview(['discount_type' => 'nominal', 'discount_value' => '200', 'product_ids' => [$teh->id]]);
        $this->assertSame(2800, $preview['rows'][0]['after']);

        // Nothing to show until there is a readable discount and a product.
        $this->assertNull($this->preview(['discount_value' => 'abc', 'product_ids' => [$teh->id]]));
        $this->assertNull($this->preview(['discount_value' => '10']));
    }

    public function test_the_preview_lists_at_most_ten_products_and_warns_about_every_covered_one(): void
    {
        $snack = Category::factory()->create();
        foreach (range(10, 21) as $i) {
            $this->product("Snack $i", 2000, $snack)->update(['cost_price' => 500]);
        }
        // Last by name, and below cost only in its larger unit.
        $zuper = $this->product('Zuper', 3000, $snack);
        $zuper->update(['cost_price' => 2500]);
        ProductUnit::factory()->for($zuper)->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 62000]);
        ShopSetting::current()->update(['min_margin_bp' => 800]);

        $preview = $this->preview(['discount_value' => '10', 'category_ids' => [$snack->id]]);

        $this->assertCount(10, $preview['rows']);
        $this->assertSame([13, ['Zuper (dus)']], [$preview['total'], $preview['belowCost']]);
        $this->assertSame('Zuper', $preview['rows'][0]['name']);
    }

    public function test_the_preview_says_whether_the_margin_stays_above_the_minimum(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $teh->update(['cost_price' => 2600]);
        ShopSetting::current()->update(['min_margin_bp' => 800]);
        $component = Livewire::actingAs($this->owner)->test(Promos::class)->call('create')->set('product_ids', [$teh->id]);

        $component->set('discount_value', '1')->assertSee(__('All products are still above the minimum margin of :percent.', ['percent' => '8%']));
        $component->set('discount_value', '10')->assertSee(__('The margin is below the minimum of :percent for: :products.', ['percent' => '8%', 'products' => 'Teh Pucuk']));
        $component->set('discount_value', '20')->assertSee(__('The promo price is below cost for: :products.', ['products' => 'Teh Pucuk']));
    }

    public function test_the_list_is_filtered_by_status_and_the_filter_survives_closing_a_sheet(): void
    {
        $teh = $this->product('Teh', 3000);
        $running = $this->promo('Promo Jalan', '2026-12-12 08:00', '2026-12-14 21:00', products: [$teh]);
        $this->promo('Promo Nanti', '2026-12-20 08:00', '2026-12-27 21:00', products: [$teh]);
        $this->promo('Promo Usai', '2026-12-01 08:00', '2026-12-02 21:00', products: [$teh]);

        Livewire::actingAs($this->owner)->test(Promos::class)
            ->assertSee(['Promo Jalan', 'Promo Nanti', 'Promo Usai', __('All').' · 3', __('Running').' · 1'])
            ->set('status', 'running')->assertSee('Promo Jalan')->assertDontSee(['Promo Nanti', 'Promo Usai'])
            ->call('confirmEnd', $running->id)->call('cancel')->assertSet('status', 'running')
            ->set('status', 'ended')->assertSee('Promo Usai')->assertDontSee(['Promo Jalan', 'Promo Nanti']);
    }

    public function test_a_price_at_cost_is_not_a_loss_and_a_margin_at_the_minimum_is_not_thin(): void
    {
        ShopSetting::current()->update(['min_margin_bp' => 800]);
        $atCost = $this->product('Teh', 3000);
        $atCost->update(['cost_price' => 2700]);
        $atMinimum = $this->product('Kopi', 5000);
        $atMinimum->update(['cost_price' => 2300]);

        $preview = $this->preview(['discount_value' => '10', 'product_ids' => [$atCost->id]]);
        $this->assertSame([[], ['Teh']], [$preview['belowCost'], $preview['belowMargin']]);

        $preview = $this->preview(['discount_value' => '50', 'product_ids' => [$atMinimum->id]]);
        $this->assertSame([[], []], [$preview['belowCost'], $preview['belowMargin']]);
    }

    public function test_a_thin_margin_only_in_a_larger_unit_names_that_unit(): void
    {
        ShopSetting::current()->update(['min_margin_bp' => 800]);
        $teh = $this->product('Teh', 3000);
        $teh->update(['cost_price' => 2000]);
        ProductUnit::factory()->for($teh)->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 56000]); // 50400 after, cost 48000

        $preview = $this->preview(['discount_value' => '10', 'product_ids' => [$teh->id]]);

        $this->assertSame([[], ['Teh (dus)']], [$preview['belowCost'], $preview['belowMargin']]);
    }

    public function test_a_sale_landing_while_a_promo_is_deleted_is_answered_not_crashed(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        StockMovement::record($teh, 10, 'adjustment', $this->owner, 'Stok awal');
        $promo = $this->promo('Promo Jalan', '2026-12-20 08:00', '2026-12-27 21:00', products: [$teh]);
        $kasir = User::factory()->kasir()->create();
        // The promo starts and sells after the "has started" check and before the row is deleted.
        Promo::deleting(function () use ($promo, $kasir, $teh) {
            $this->travelTo($promo->starts_at);
            $this->sell($kasir, [[$teh->baseUnit(), 1]]);
        });

        $component = Livewire::actingAs($this->owner)->test(Promos::class)->call('delete', $promo->id)->assertHasErrors('promo');

        $this->assertSame(__(':name has started, so it cannot be deleted, only ended.', ['name' => 'Promo Jalan']), $component->errors()->first('promo'));
        $this->assertModelExists($promo);
    }

    public function test_a_new_promo_shows_itself_whatever_the_filter_was(): void
    {
        $teh = $this->product('Teh', 3000);
        $later = $this->promo('Promo Nanti', '2026-12-28 08:00', '2026-12-29 21:00', products: [$teh]);

        $component = Livewire::actingAs($this->owner)->test(Promos::class)->set('status', 'ended')->call('create')
            ->set('name', 'Promo Gajian')->set('discount_value', '10')
            ->set('starts_at', '2026-12-20T08:00')->set('ends_at', '2026-12-27T21:00')->set('product_ids', [$teh->id])
            ->call('save')->assertHasNoErrors()->assertSet('status', '')->assertSee('Promo Gajian');

        // Editing leaves the filter alone.
        $component->set('status', 'scheduled')->call('edit', $later->id)->call('save')->assertHasNoErrors()->assertSet('status', 'scheduled');
    }

    public function test_the_end_now_button_names_its_promo(): void
    {
        $this->promo('Promo Jalan', '2026-12-12 08:00', '2026-12-14 21:00', products: [$this->product('Teh', 3000)]);

        Livewire::actingAs($this->owner)->test(Promos::class)
            ->assertSeeHtml('aria-label="'.e(__('End now: :name', ['name' => 'Promo Jalan'])).'"');
    }

    public function test_a_running_promo_refuses_a_past_end_and_every_other_change(): void
    {
        $teh = $this->product('Teh Pucuk', 3000);
        $kopi = $this->product('Kopi', 2000);
        $snack = Category::factory()->create();
        $promo = $this->promo('Promo Jalan', '2026-12-12 08:00', '2026-12-14 21:00', products: [$teh]);
        $before = $promo->refresh()->getAttributes();
        $edit = fn () => Livewire::actingAs($this->owner)->test(Promos::class)->call('edit', $promo->id);

        $edit()->set('ends_at', '2026-12-13T09:00')->call('save')->assertHasErrors('ends_at');
        foreach ([
            ['name', 'Nama Lain'], ['discount_type', 'nominal'], ['starts_at', '2026-12-12T09:00'],
            ['product_ids', [$teh->id, $kopi->id]], ['category_ids', [$snack->id]],
        ] as [$field, $value]) {
            $component = $edit()->set($field, $value);
            if ($field === 'discount_type') {
                $component->set('discount_value', '1000');
            }
            $component->call('save')->assertHasErrors('promo');
        }

        $this->assertSame($before, $promo->refresh()->getAttributes());
        $this->assertSame([[$teh->id], []], [$promo->products->modelKeys(), $promo->categories->modelKeys()]);
    }

    private function preview(array $fields): ?array
    {
        $component = Livewire::actingAs($this->owner)->test(Promos::class)->call('create');
        foreach ($fields as $field => $value) {
            $component->set($field, $value);
        }

        return $component->viewData('preview');
    }

    /** Fills and submits the create form; defaults are a 10% promo from 20 to 27 Dec. */
    private function form(array $fields): Testable
    {
        $component = Livewire::actingAs($this->owner)->test(Promos::class)->call('create');
        foreach ($fields + [
            'name' => 'Promo Gajian',
            'discount_type' => 'percent',
            'discount_value' => '10',
            'starts_at' => '2026-12-20T08:00',
            'ends_at' => '2026-12-27T21:00',
            'product_ids' => [],
            'category_ids' => [],
        ] as $field => $value) {
            $component->set($field, $value);
        }

        return $component->call('save');
    }

    private function product(string $name, int $price, ?Category $category = null): Product
    {
        $product = Product::factory()->for($category ?? Category::factory())->create(['name' => $name]);
        $product->baseUnit()->update(['sell_price' => $price]);

        return $product;
    }

    /** @param  list<Product>  $products  @param  list<Category>  $categories */
    private function promo(string $name, string $starts, string $ends, array $products = [], array $categories = []): Promo
    {
        $promo = Promo::factory()->create([
            'name' => $name,
            'starts_at' => CarbonImmutable::parse($starts, 'Asia/Jakarta'),
            'ends_at' => CarbonImmutable::parse($ends, 'Asia/Jakarta'),
        ]);
        $promo->products()->attach(array_map(fn (Product $p) => $p->id, $products));
        $promo->categories()->attach(array_map(fn (Category $c) => $c->id, $categories));

        return $promo;
    }
}

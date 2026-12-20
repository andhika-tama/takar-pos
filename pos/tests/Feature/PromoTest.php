<?php

namespace Tests\Feature;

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
        $this->assertSame(__(':name has sales, so it cannot be deleted. You can end it early.', ['name' => 'Promo Jalan']), $component->errors()->first('promo'));
        $this->assertModelExists($sold);

        Livewire::actingAs($this->owner)->test(Promos::class)->call('delete', $unsold->id)->assertHasNoErrors();
        $this->assertModelMissing($unsold);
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

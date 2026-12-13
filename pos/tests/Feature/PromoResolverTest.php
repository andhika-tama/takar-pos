<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Promo;
use App\Support\PromoResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** PROMO-4, plan "Promo resolution": in force means starts_at <= t < ends_at; direct beats category, then earlier start, then lower id. */
class PromoResolverTest extends TestCase
{
    use RefreshDatabase;

    private Category $minuman;

    private Product $teh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->minuman = Category::factory()->create();
        $this->teh = Product::factory()->for($this->minuman)->create();
    }

    public function test_a_promo_is_in_force_from_its_start_until_just_before_its_end(): void
    {
        $promo = $this->promo('2026-12-20 08:00', '2026-12-27 21:00', products: [$this->teh]);

        $this->assertNull(PromoResolver::forProduct($this->teh, $this->at('2026-12-20 07:59:59.999999')));
        $this->assertTrue($promo->is(PromoResolver::forProduct($this->teh, $this->at('2026-12-20 08:00'))));
        $this->assertTrue($promo->is(PromoResolver::forProduct($this->teh, $this->at('2026-12-27 20:59:59.999999'))));
        $this->assertNull(PromoResolver::forProduct($this->teh, $this->at('2026-12-27 21:00')));
        // The same moment written in another zone.
        $this->assertTrue($promo->is(PromoResolver::forProduct($this->teh, CarbonImmutable::parse('2026-12-20 09:00', 'Asia/Makassar'))));
        $this->assertNull(PromoResolver::forProduct(Product::factory()->create(), $this->at('2026-12-21 08:00')));
    }

    public function test_a_category_promo_covers_the_products_in_it(): void
    {
        $promo = $this->promo('2026-12-20 08:00', '2026-12-27 21:00', categories: [$this->minuman]);

        $this->assertTrue($promo->is(PromoResolver::forProduct($this->teh, $this->at('2026-12-21 08:00'))));
    }

    public function test_direct_coverage_beats_category_then_the_earlier_start_then_the_lower_id(): void
    {
        // Overlaps are refused when saving; a product moving category can still create one.
        $category = $this->promo('2026-12-19 08:00', '2026-12-27 21:00', categories: [$this->minuman]);
        $this->promo('2026-12-20 08:00', '2026-12-27 21:00', products: [$this->teh]); // later start
        $earlierDirect = $this->promo('2026-12-20 07:00', '2026-12-27 21:00', products: [$this->teh]);
        $this->promo('2026-12-20 07:00', '2026-12-27 21:00', products: [$this->teh]); // same start, higher id

        $this->assertTrue($category->is(PromoResolver::forProduct($this->teh, $this->at('2026-12-19 09:00'))));
        $this->assertTrue($earlierDirect->is(PromoResolver::forProduct($this->teh, $this->at('2026-12-21 08:00'))));
    }

    public function test_the_active_map_lists_promos_per_product_in_resolution_order(): void
    {
        $kopi = Product::factory()->for($this->minuman)->create();
        $other = Product::factory()->create();
        $category = $this->promo('2026-12-13 08:00', '2026-12-16 21:00', categories: [$this->minuman]);
        $direct = $this->promo('2026-12-14 08:00', '2026-12-15 21:00', products: [$this->teh]);
        $upcoming = $this->promo('2026-12-19 08:00', '2026-12-25 21:00', products: [$other]);
        $this->promo('2026-12-01 08:00', '2026-12-10 21:00', products: [$this->teh]); // ended
        $this->promo('2026-12-21 08:00', '2026-12-25 21:00', products: [$this->teh]); // starts after the window

        $map = PromoResolver::activeMap($this->at('2026-12-13 10:00'), $this->at('2026-12-20 10:00'));

        $ids = array_map(fn (array $promos) => array_column($promos, 'id'), $map);
        ksort($ids);
        $this->assertSame([
            $this->teh->id => [$direct->id, $category->id],
            $kopi->id => [$category->id],
            $other->id => [$upcoming->id],
        ], $ids);
        $this->assertSame(['id', 'name', 'discount_type', 'discount_value', 'starts_at', 'ends_at'], array_keys($map[$kopi->id][0]));
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Asia/Jakarta');
    }

    /** @param  list<Product>  $products  @param  list<Category>  $categories */
    private function promo(string $starts, string $ends, array $products = [], array $categories = []): Promo
    {
        $promo = Promo::factory()->create(['starts_at' => $this->at($starts), 'ends_at' => $this->at($ends)]);
        $promo->products()->attach(array_map(fn (Product $p) => $p->id, $products));
        $promo->categories()->attach(array_map(fn (Category $c) => $c->id, $categories));

        return $promo;
    }
}

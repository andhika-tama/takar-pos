<?php

namespace Tests\Feature;

use App\Http\Controllers\PosController;
use App\Models\Category;
use App\Models\DiscountLimitChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** SELL-10, SELL-11, PROMO-6, PROMO-7, UNIT-3: the till page (GET /pos), its embedded catalog, and the checkout fixes it needs. */
class PosScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create(['name' => 'Rina']);
    }

    private function catalog(TestResponse $response): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="till-catalog">(.*?)</script>#s', $response->getContent(), $m));

        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function stocked(string $name, int $stock, int $price, ?Category $category = null): Product
    {
        $product = Product::factory()->create(['name' => $name, 'cost_price' => 2777] + ($category ? ['category_id' => $category->id] : []));
        $product->baseUnit()->update(['sell_price' => $price, 'barcode' => '899'.$product->id]);
        StockMovement::record($product, $stock, 'adjustment', $this->owner, 'Stok awal');

        return $product;
    }

    public function test_a_kasir_lands_on_the_till(): void
    {
        $this->actingAs($this->kasir)->get('/')->assertRedirect('/pos');
        $this->get('/pos')->assertOk()->assertSee('x-data="till"', false)->assertSee('Rina');
        $this->assertSame(PosController::class, Route::getRoutes()->getByName('pos')->getActionName());
    }

    public function test_the_page_embeds_the_catalog_without_cost_prices(): void
    {
        $sembako = Category::factory()->create(['name' => 'Sembako']);
        $indomie = $this->stocked('Indomie Goreng', 30, 3500, $sembako);
        $dus = ProductUnit::factory()->for($indomie)->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 80000, 'barcode' => null]);
        ProductUnit::factory()->for($indomie)->create(['name' => 'pak', 'factor' => 5, 'deactivated_at' => now()]);
        $gone = $this->stocked('Barang Lama', 3, 1000);
        $gone->forceFill(['deactivated_at' => now()])->save();
        $gone->baseUnit()->update(['barcode' => '8990001']);
        ProductUnit::factory()->for($indomie)->create(['name' => 'box', 'factor' => 12, 'barcode' => '8990002', 'deactivated_at' => now()]);
        $promo = Promo::factory()->create(['name' => 'Promo Gajian', 'discount_type' => 'nominal', 'discount_value' => 500, 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(3)]);
        $promo->categories()->attach($sembako->id);
        Promo::factory()->create(['starts_at' => now()->addDays(8), 'ends_at' => now()->addDays(9)])->products()->attach($indomie->id); // beyond 7 days
        DiscountLimitChange::create(['limit_bp' => 1500, 'effective_at' => now()->subHour(), 'created_by' => $this->owner->id]);
        ShopSetting::current()->update(['business_name' => 'Toko Bu Sari', 'address' => 'Jl. Mawar 12', 'tax_enabled' => true, 'tax_rate_bp' => 1100]);

        $response = $this->actingAs($this->kasir)->get('/pos')->assertOk();
        $catalog = $this->catalog($response);

        $this->assertStringNotContainsString('cost', json_encode($catalog));
        $this->assertStringNotContainsString('2777', json_encode($catalog));
        $this->assertSame(['Indomie Goreng'], array_column($catalog['products'], 'name'));
        $this->assertSame([
            'id' => $indomie->id,
            'name' => 'Indomie Goreng',
            'category_id' => $sembako->id,
            'stock_on_hand' => 30,
            'low_stock_threshold' => 5,
            'promo_ids' => [$promo->id],
            'units' => [
                ['id' => $indomie->baseUnit()->id, 'name' => 'pcs', 'factor' => 1, 'sell_price' => 3500, 'barcode' => '899'.$indomie->id],
                ['id' => $dus->id, 'name' => 'dus', 'factor' => 24, 'sell_price' => 80000, 'barcode' => null],
            ],
        ], $catalog['products'][0]);
        $this->assertEqualsCanonicalizing(['8990001', '8990002'], $catalog['inactive_barcodes']); // a deactivated product's unit and a deactivated unit
        $this->assertContains(['id' => $sembako->id, 'name' => 'Sembako'], $catalog['categories']);
        $this->assertSame([[
            'id' => $promo->id,
            'name' => 'Promo Gajian',
            'type' => 'nominal',
            'value' => 500,
            'starts_at' => now()->addDays(2)->toIso8601String(),
            'ends_at' => now()->addDays(3)->toIso8601String(),
            'product_ids' => [$indomie->id], // through its category; the deactivated product is in another one
        ]], $catalog['promos']);
        $this->assertSame(['enabled' => true, 'rate_bp' => 1100], $catalog['tax']);
        $this->assertSame(1500, $catalog['discount_limit_bp']);
        $this->assertSame(['id' => $this->kasir->id, 'name' => 'Rina', 'role' => 'kasir'], $catalog['user']);
        $this->assertSame(['business_name' => 'Toko Bu Sari', 'address' => 'Jl. Mawar 12', 'time_zone' => 'Asia/Jakarta'], $catalog['shop']);
        $this->assertSame(now()->toIso8601String(), $catalog['generated_at']);
    }

    public function test_products_list_in_one_column_under_640_px_and_tiles_from_640_px(): void
    {
        $content = $this->actingAs($this->kasir)->get('/pos')->getContent();

        $this->assertSame(1, preg_match('#<ul[^>]*data-product-list[^>]*class="([^"]*)"#', $content, $m));
        $classes = explode(' ', $m[1]);
        $this->assertContains('flex-col', $classes); // one column under 640 px
        $this->assertContains('sm:grid', $classes);
        $this->assertContains('sm:grid-tiles', $classes);
        $this->assertNotContains('grid-tiles', $classes);
    }

    public function test_category_buttons_sit_above_the_list(): void
    {
        Category::factory()->create(['name' => 'Minuman']);
        $content = $this->actingAs($this->kasir)->get('/pos')->assertSeeInOrder(['Semua', 'Minuman', 'data-product-list'], false)->getContent();

        $this->assertMatchesRegularExpression('#<button[^>]*@click="category = null"#', $content);
        $this->assertMatchesRegularExpression('#<button[^>]*@click="category = \d+"[^>]*>\s*Minuman#', $content);
    }

    public function test_the_till_keeps_day_closing_and_sign_out_reachable(): void
    {
        $this->actingAs($this->kasir)->get('/pos')
            ->assertSee(route('closing'))
            ->assertSee('action="'.route('logout').'"', false);
    }

    public function test_the_give_up_confirm_and_menu_are_trapped_dialogs_and_the_blocked_reason_is_shown(): void
    {
        $content = $this->actingAs($this->kasir)->get('/pos')->getContent();

        // DESIGN.md Sheets: a final-action confirm is closed by its buttons only; both dialogs trap focus.
        $this->assertMatchesRegularExpression('#<div id="give-up-sheet" popover="manual" role="alertdialog" aria-modal="true"[^>]*x-trap#', $content);
        $this->assertMatchesRegularExpression('#<div id="till-menu" popover role="dialog" aria-modal="true"[^>]*x-trap#', $content);
        $this->assertStringContainsString('sm:inset-0 sm:m-auto sm:h-fit sm:w-120', substr($content, strpos($content, 'id="till-menu"'), 700));
        // P6: the reason Selesaikan is disabled is visible.
        $this->assertMatchesRegularExpression('#id="finish-reason"[^>]*x-text="blocked"#', $content);
        $this->assertStringContainsString('"scan_out_of_stock":"'.__('No stock left').'"', str_replace(['\u0022'], '"', $content));
    }

    public function test_the_owner_phone_navigation_has_a_jual_item(): void
    {
        $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('href="'.route('pos').'"', false)->assertSee('Jual');
    }

    private function checkout(array $body, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->kasir)->postJson('/pos/checkout', $body);
    }

    private function body(Product $product, array $override = []): array
    {
        return $override + [
            'checkout_key' => (string) Str::uuid(),
            'lines' => [['product_unit_id' => $product->baseUnit()->id, 'quantity' => 2, 'promo_id' => null]],
            'payment' => ['method' => 'tunai', 'paid' => 100000],
            'client_total' => 7000,
        ];
    }

    public function test_the_rejected_cart_names_each_line_unit_price_and_promo_for_the_till_to_resync(): void
    {
        $teh = $this->stocked('Teh Pucuk', 10, 3500);
        $promo = Promo::factory()->create(['discount_type' => 'percent', 'discount_value' => 1000]);
        $promo->products()->attach($teh->id);

        $response = $this->checkout($this->body($teh))->assertStatus(422)->assertJsonPath('reason', 'promo_changed');

        $this->assertSame([
            'item_discount' => 700,
            'price_source' => 'promo',
            'transaction_discount_share' => 0,
            'net_total' => 6300,
            'tax_share' => 0,
            'product_unit_id' => $teh->baseUnit()->id,
            'unit_price' => 3500,
            'promo_id' => $promo->id,
        ], $response->json('cart.lines.0'));

        $teh->baseUnit()->update(['sell_price' => 4000]);
        $this->checkout($this->body($teh, ['lines' => [['product_unit_id' => $teh->baseUnit()->id, 'quantity' => 2, 'promo_id' => $promo->id]]]))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'price_mismatch')
            ->assertJsonPath('cart.lines.0.unit_price', 4000)
            ->assertJsonPath('cart.lines.0.promo_id', $promo->id);
    }

    public function test_qris_takes_no_cash_amount(): void
    {
        $teh = $this->stocked('Teh Pucuk', 10, 3500);

        $this->checkout($this->body($teh, ['payment' => ['method' => 'qris', 'paid' => null, 'confirmed' => true]]))->assertCreated();
        $this->checkout($this->body($teh, ['payment' => ['method' => 'tunai', 'paid' => null]]))->assertStatus(422)->assertJsonValidationErrors('payment.paid');
    }

    public function test_an_unconfirmed_qris_payment_has_its_own_message(): void
    {
        $teh = $this->stocked('Teh Pucuk', 10, 3500);

        $qris = $this->checkout($this->body($teh, ['payment' => ['method' => 'qris', 'confirmed' => false]]))->assertStatus(422)->assertJsonPath('reason', 'payment');
        $tunai = $this->checkout($this->body($teh, ['payment' => ['method' => 'tunai', 'paid' => 1000]]))->assertStatus(422)->assertJsonPath('reason', 'payment');

        $this->assertSame(__('The QRIS payment is not confirmed yet.'), $qris->json('message'));
        $this->assertSame(__('The payment does not cover the total.'), $tunai->json('message'));
    }
}

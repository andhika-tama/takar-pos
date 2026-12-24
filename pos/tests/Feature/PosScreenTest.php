<?php

namespace Tests\Feature;

use App\Http\Controllers\PosController;
use App\Models\Category;
use App\Models\DiscountLimitChange;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\Sale;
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
                ['id' => $indomie->baseUnit()->id, 'name' => 'pcs', 'factor' => 1, 'sell_price' => 3500, 'tiers' => [], 'barcode' => '899'.$indomie->id],
                ['id' => $dus->id, 'name' => 'dus', 'factor' => 24, 'sell_price' => 80000, 'tiers' => [], 'barcode' => null],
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

    public function test_the_status_sheet_and_menu_are_trapped_dialogs_and_the_blocked_reason_is_shown(): void
    {
        $content = $this->actingAs($this->kasir)->get('/pos')->getContent();

        // Both dialogs trap focus. Ruling M4-9: the give-up sheet is gone; a lost answer queues the sale.
        $this->assertMatchesRegularExpression('#<div id="till-status" popover role="dialog" aria-modal="true"[^>]*x-trap#', $content);
        $this->assertMatchesRegularExpression('#<div id="till-menu" popover role="dialog" aria-modal="true"[^>]*x-trap#', $content);
        $this->assertStringContainsString('sm:inset-0 sm:m-auto sm:h-fit sm:w-120', substr($content, strpos($content, 'id="till-menu"'), 700));
        $this->assertStringNotContainsString('give-up-sheet', $content);
        // P6: the reason Selesai is disabled is visible.
        $this->assertMatchesRegularExpression('#id="finish-reason"[^>]*x-text="blocked"#', $content);
        $this->assertStringContainsString('"scan_out_of_stock":"'.__('No stock left').'"', str_replace(['\u0022'], '"', $content));
    }

    public function test_the_app_bar_status_opens_the_device_sales_on_every_till_view(): void
    {
        $content = $this->actingAs($this->kasir)->get('/pos')->getContent();

        // OFF-11: the status sits in the app bar (outside the views), a 44 px target that opens the sheet.
        $header = substr($content, strpos($content, '<header'), strpos($content, '</header>') - strpos($content, '<header'));
        $this->assertMatchesRegularExpression('#<button type="button" popovertarget="till-status"[^>]*class="[^"]*\bh-11\b#', $header);
        $this->assertStringContainsString('x-text="status.text"', $header);
        $this->assertStringContainsString('data-sync-url="'.route('api.sync.sales').'"', $content);
        $this->assertStringContainsString('data-devices-url="'.route('api.devices.store').'"', $content);

        // The sheet: sign-in link while sync is paused, the storage warning, counts, and rejected sales with their reason.
        $sheet = substr($content, strpos($content, 'id="till-status"'));
        $sheet = substr($sheet, 0, strpos($sheet, 'id="till-menu"'));
        $this->assertMatchesRegularExpression('#x-show="syncState === \'signin\'"[\s\S]*href="'.preg_quote(route('login'), '#').'"#', $sheet);
        $this->assertStringContainsString('x-show="!persisted"', $sheet);
        $this->assertStringContainsString('x-for="sale in rejectedList"', $sheet);
        $this->assertStringContainsString('x-for="sale in unsentList"', $sheet);
        $this->assertStringContainsString(e(__('Do not clear the browser data: unsent sales are kept only on this device.')), $sheet);

        preg_match('#<script type="application/json" id="till-text">(.*?)</script>#s', $content, $m);
        $text = json_decode($m[1], true);
        $this->assertSame([
            'status_unsent' => ':count belum terkirim', 'status_sending' => 'Mengirim :count…', 'status_rejected' => ':count ditolak',
            'status_stale' => 'Data :hours jam lalu', 'status_signin' => 'Masuk lagi',
        ], array_intersect_key($text, array_flip(['status_unsent', 'status_sending', 'status_rejected', 'status_stale', 'status_signin'])));
        $this->assertSame('Harga tidak sama dengan harga saat penjualan.', $text['rejected_price_mismatch']);
        $this->assertArrayNotHasKey('no_answer', $text);
    }

    public function test_sign_out_and_the_closing_count_are_guarded_while_sales_are_unsent(): void
    {
        $guard = fn (string $message) => '#<form[^>]*data-unsent-guard="'.preg_quote(e($message), '#').'"[\s\S]*?data-unsent-refusal[\s\S]*?</form>#';
        $signOut = __('Cannot sign out: :count sales not sent yet.');
        $this->assertSame('Keluar tidak bisa: :count transaksi belum terkirim.', $signOut);

        $till = $this->actingAs($this->kasir)->get('/pos')->getContent();
        $this->assertSame(1, preg_match_all($guard($signOut), $till));
        $home = $this->actingAs($this->owner)->get('/')->getContent();
        $this->assertSame(2, preg_match_all($guard($signOut), $home)); // side menu and the phone "More" sheet
        $this->assertSame(substr_count($home, 'action="'.route('logout').'"'), 2);

        $closing = $this->actingAs($this->kasir)->get('/closing')->getContent();
        $this->assertMatchesRegularExpression('#<form wire:submit="confirm"[^>]*data-unsent-guard="'.preg_quote(e(__('Day closing has to wait: :count sales not sent yet. Connect to the internet and wait until they are sent.')), '#').'"#', $closing);
    }

    public function test_the_owner_phone_navigation_has_a_kasir_item(): void
    {
        $html = $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('href="'.route('pos').'"', false)->getContent();
        // "Kasir" is a common word on the page, so it must sit inside the phone navigation's link to the till.
        $this->assertSame(1, preg_match('~<nav data-phone-nav[\s\S]*?</nav>~', $html, $nav));
        $this->assertMatchesRegularExpression('~href="'.preg_quote(route('pos'), '~').'"[^>]*>(?:(?!</a>).)*?Kasir\s*</a>~s', $nav[0]);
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
            'unit_price' => 3500,
            'item_discount' => 700,
            'price_source' => 'promo',
            'transaction_discount_share' => 0,
            'net_total' => 6300,
            'tax_share' => 0,
            'product_unit_id' => $teh->baseUnit()->id,
            'promo_id' => $promo->id,
        ], $response->json('cart.lines.0'));

        $teh->baseUnit()->update(['sell_price' => 4000]);
        $this->checkout($this->body($teh, ['lines' => [['product_unit_id' => $teh->baseUnit()->id, 'quantity' => 2, 'promo_id' => $promo->id]]]))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'price_mismatch')
            ->assertJsonPath('cart.lines.0.unit_price', 4000)
            ->assertJsonPath('cart.lines.0.promo_id', $promo->id);
    }

    public function test_a_checkout_from_a_till_of_another_user_records_nothing(): void
    {
        $teh = $this->stocked('Teh Pucuk', 10, 3500);
        $siti = User::factory()->kasir()->create(['name' => 'Siti']);

        // Rina's till was left open; Siti signed in on the same device since.
        $response = $this->checkout($this->body($teh, ['cashier_id' => $this->kasir->id]), $siti)->assertStatus(422)->assertJsonPath('reason', 'cashier');

        $this->assertStringContainsString('Siti', $response->json('message'));
        $this->assertSame([0, 0, 0], [Sale::count(), Payment::count(), StockMovement::where('type', 'sale')->count()]);
        $this->assertSame(10, $teh->refresh()->stock_on_hand);

        $this->checkout($this->body($teh, ['cashier_id' => $siti->id]), $siti)->assertCreated();
        $this->assertSame($siti->id, Sale::sole()->cashier_id);
        $this->checkout($this->body($teh, ['cashier_id' => 'x']), $siti)->assertStatus(422)->assertJsonValidationErrors('cashier_id');
    }

    public function test_a_recorded_key_sent_again_after_another_user_signed_in_still_returns_its_sale(): void
    {
        $teh = $this->stocked('Teh Pucuk', 10, 3500);
        $body = $this->body($teh, ['cashier_id' => $this->kasir->id]);
        $id = $this->checkout($body)->assertCreated()->json('sale_id');

        $this->checkout($body, User::factory()->kasir()->create())->assertOk()->assertJsonPath('sale_id', $id);

        $this->assertSame($this->kasir->id, Sale::sole()->cashier_id);
        $this->assertSame(8, $teh->refresh()->stock_on_hand);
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

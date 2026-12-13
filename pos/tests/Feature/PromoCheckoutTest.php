<?php

namespace Tests\Feature;

use App\Actions\Checkout;
use App\Actions\CheckoutRequest;
use App\Exceptions\CheckoutRejected;
use App\Models\Product;
use App\Models\Promo;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** PROMO-4..PROMO-6 at checkout: the server decides the promo; a till that saw another promo is told promo_changed. */
class PromoCheckoutTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $kasir;

    private Product $teh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->kasir = User::factory()->kasir()->create();
        $this->teh = Product::factory()->create(['name' => 'Teh Pucuk']);
        $this->teh->baseUnit()->update(['sell_price' => 3000]);
        StockMovement::record($this->teh, 10, 'adjustment', User::factory()->owner()->create(), 'Stok awal');
    }

    public function test_a_promo_in_force_is_applied_and_kept_on_the_sale_line(): void
    {
        $promo = $this->promo('2026-12-13 08:00', '2026-12-14 21:00');

        $sale = $this->sell($this->kasir, [[$this->teh->baseUnit(), 2]]);

        $this->assertSame(5400, $sale->grand_total);
        $item = $sale->items()->sole();
        $this->assertSame(['promo', 600, $promo->id, 'Promo Gajian', 3000, null],
            [$item->price_source, $item->item_discount, $item->promo_id, $item->promo_name, $item->unit_price, $item->manual_discount_type]);
    }

    public function test_a_promo_that_started_after_the_cart_was_built_is_refused_as_promo_changed(): void
    {
        $this->promo('2026-12-13 10:05', '2026-12-14 21:00');
        $request = $this->request(promoId: null, total: 6000); // built at 10:00, before the promo

        $this->travel(10)->minutes();
        $rejection = $this->rejected($request);

        $this->assertSame(CheckoutRejected::PROMO_CHANGED, $rejection->reason);
        $this->assertSame(5400, $rejection->cart->grandTotal); // the server's cart, with the promo
        $this->assertSame(0, Sale::count());
    }

    public function test_a_promo_that_ended_after_the_cart_was_built_is_refused_as_promo_changed(): void
    {
        $promo = $this->promo('2026-12-13 08:00', '2026-12-13 10:05');
        $request = $this->request(promoId: $promo->id, total: 5400);

        $this->travel(10)->minutes();

        $this->assertSame(CheckoutRejected::PROMO_CHANGED, $this->rejected($request)->reason);
        $this->assertSame(0, Sale::count());
    }

    public function test_a_promo_change_wins_over_a_discount_the_promo_made_invalid(): void
    {
        $this->promo('2026-12-13 10:05', '2026-12-14 21:00');
        // Rp5.500 off a Rp6.000 cart fits at 10:00; with the promo the cart is Rp5.400, so pricing rejects it.
        $request = [...$this->request(promoId: null, total: 500), 'transaction_discount' => ['type' => 'nominal', 'value' => 5500]];

        $this->travel(10)->minutes();
        $rejection = $this->rejected($request);

        $this->assertSame(CheckoutRejected::PROMO_CHANGED, $rejection->reason);
        $this->assertNotNull($rejection->cart);
        $this->assertSame(0, Sale::count());
    }

    public function test_sold_at_is_the_instant_the_promo_was_resolved(): void
    {
        $this->promo('2026-12-13 08:00', '2026-12-14 21:00');

        $sale = $this->sell($this->kasir, [[$this->teh->baseUnit(), 1]]);

        $this->assertTrue($sale->sold_at->equalTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta')));
    }

    public function test_a_manual_discount_on_a_promo_line_is_refused(): void
    {
        $promo = $this->promo('2026-12-13 08:00', '2026-12-14 21:00');
        $request = $this->request(promoId: $promo->id, total: 5300, manualDiscount: ['type' => 'nominal', 'value' => 100]);

        $this->assertSame(CheckoutRejected::INVALID_DISCOUNT, $this->rejected($request)->reason);
        $this->assertSame(0, SaleItem::count());
    }

    public function test_the_server_ignores_a_promo_value_from_the_client(): void
    {
        $promo = $this->promo('2026-12-13 08:00', '2026-12-14 21:00');

        $this->actingAs($this->kasir)->postJson('/pos/checkout', [
            ...$this->request(promoId: $promo->id, total: 0),
            'lines' => [['product_unit_id' => $this->teh->baseUnit()->id, 'quantity' => 2, 'promo_id' => $promo->id, 'promo' => ['type' => 'percent', 'value' => 10000]]],
            'payment' => ['method' => 'tunai', 'paid' => 0],
        ])->assertUnprocessable()->assertJsonPath('reason', CheckoutRejected::PRICE_MISMATCH)->assertJsonPath('cart.grand_total', 5400);

        $this->actingAs($this->kasir)->postJson('/pos/checkout', $this->request(promoId: $promo->id, total: 5400))
            ->assertCreated();
        $this->assertSame($promo->id, SaleItem::sole()->promo_id);
    }

    public function test_the_promo_id_must_be_an_integer(): void
    {
        $this->actingAs($this->kasir)->postJson('/pos/checkout', [
            ...$this->request(promoId: null, total: 6000),
            'lines' => [['product_unit_id' => $this->teh->baseUnit()->id, 'quantity' => 2, 'promo_id' => '5']],
        ])->assertJsonValidationErrors('lines.0.promo_id');
    }

    /** 2 pcs of Teh at Rp3.000, paid exactly. */
    private function request(?int $promoId, int $total, ?array $manualDiscount = null): array
    {
        return [
            'checkout_key' => (string) Str::uuid(),
            'lines' => [['product_unit_id' => $this->teh->baseUnit()->id, 'quantity' => 2, 'promo_id' => $promoId, 'manual_discount' => $manualDiscount]],
            'payment' => ['method' => 'tunai', 'paid' => $total],
            'client_total' => $total,
        ];
    }

    private function rejected(array $request): CheckoutRejected
    {
        try {
            app(Checkout::class)->handle(CheckoutRequest::fromArray($request), $this->kasir);
        } catch (CheckoutRejected $e) {
            return $e;
        }
        $this->fail('The checkout was not refused.');
    }

    /** A 10% promo on Teh. */
    private function promo(string $starts, string $ends): Promo
    {
        $promo = Promo::factory()->create([
            'name' => 'Promo Gajian',
            'discount_type' => 'percent',
            'discount_value' => 1000,
            'starts_at' => CarbonImmutable::parse($starts, 'Asia/Jakarta'),
            'ends_at' => CarbonImmutable::parse($ends, 'Asia/Jakarta'),
        ]);
        $promo->products()->attach($this->teh->id);

        return $promo;
    }
}

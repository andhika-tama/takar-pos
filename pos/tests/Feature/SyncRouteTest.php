<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SyncSalesController;
use App\Models\Device;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\RejectedSync;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** OFF-4, OFF-9: POST /api/sync/sales answers 201, 200, 422, and keeps customer data out. */
class SyncRouteTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $kasir;

    private string $deviceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kasir = User::factory()->kasir()->create();
        $this->deviceId = (string) Str::uuid();
    }

    public function test_a_deactivated_kasir_gets_401_json_not_a_redirect_and_nothing_is_recorded(): void
    {
        $unit = $this->stocked(10, 3000);
        $this->kasir->forceFill(['active' => false])->save();

        // A redirect to the sign-in page is followed by fetch to a 200 page, which a till would read as "recorded".
        foreach (['/api/sync/sales' => $this->body($unit, 2), '/pos/checkout' => $this->body($unit, 1)] as $url => $body) {
            $this->actingAs($this->kasir)->postJson($url, $body)
                ->assertUnauthorized()
                ->assertExactJson(['message' => __('Your account has been deactivated. Ask the Owner to activate it again.')]);
            $this->assertGuest();
        }
        $this->assertSame(0, Sale::count());
        $this->assertSame(10, $unit->product->refresh()->stock_on_hand);
    }

    public function test_a_new_sale_is_201_and_the_same_key_again_is_200(): void
    {
        $unit = $this->stocked(10, 3000);
        $body = $this->body($unit, 2);

        $first = $this->actingAs($this->kasir)->postJson('/api/sync/sales', $body)->assertCreated();
        $again = $this->actingAs($this->kasir)->postJson('/api/sync/sales', $body)->assertOk();

        $sale = Sale::sole();
        foreach ([$first, $again] as $response) {
            $response->assertJsonPath('sale_id', $sale->id)
                ->assertJsonPath('number', $sale->number)
                ->assertJsonPath('receipt_url', route('sales.receipt', $sale));
        }
        $this->assertSame(['created', 'duplicate'], [$first->json('status'), $again->json('status')]);
        $this->assertSame(8, $unit->product->refresh()->stock_on_hand);
    }

    public function test_a_key_already_sold_online_is_200_with_that_sale(): void
    {
        $unit = $this->stocked(10, 3000);
        $online = $this->sell($this->kasir, [[$unit, 1]]);

        $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1, ['checkout_key' => $online->checkout_key]))
            ->assertOk()->assertJsonPath('status', 'duplicate')->assertJsonPath('sale_id', $online->id);

        $this->assertSame(1, Sale::count());
    }

    public function test_a_refused_sale_is_422_with_its_reason_code_and_a_message_and_is_kept(): void
    {
        $unit = $this->stocked(10, 3000);
        $body = $this->body($unit, 2, ['lines' => [['product_unit_id' => $unit->id, 'quantity' => 2, 'unit_price' => 2500]]]);

        $this->actingAs($this->kasir)->postJson('/api/sync/sales', $body)->assertStatus(422)
            ->assertJsonPath('status', 'rejected')->assertJsonPath('reason_code', 'price_mismatch')
            ->assertJsonStructure(['message']);
        // A resend answers the same.
        $this->actingAs($this->kasir)->postJson('/api/sync/sales', $body)->assertStatus(422)->assertJsonPath('reason_code', 'price_mismatch');

        $this->assertSame(1, RejectedSync::count());
        $this->assertSame(0, Sale::count());
    }

    public function test_each_reason_code_has_a_translated_message(): void
    {
        app()->setLocale('id');
        $this->assertSame(['price_mismatch', 'promo_mismatch', 'discount_limit', 'unknown_product', 'invalid_payload'], array_keys(SyncSalesController::MESSAGES));
        foreach (SyncSalesController::MESSAGES as $code => $english) {
            $this->assertNotSame($english, __($english), $code);
        }

        $unit = $this->stocked(10, 3000);
        $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1, ['lines' => [['product_unit_id' => 999999, 'quantity' => 1, 'unit_price' => 3000]]]))
            ->assertStatus(422)->assertJsonPath('reason_code', 'unknown_product');
    }

    public function test_a_missing_csrf_token_is_419(): void
    {
        $this->app->bind(PreventRequestForgery::class, EnforcedForgeryCheck::class);
        $unit = $this->stocked(10, 3000);

        $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1))->assertStatus(419);

        $this->assertSame(0, Sale::count());
    }

    public function test_signed_out_is_401(): void
    {
        $unit = $this->stocked(10, 3000);

        $this->postJson('/api/sync/sales', $this->body($unit, 1))->assertUnauthorized();
    }

    public function test_both_roles_can_sync_and_the_device_is_registered(): void
    {
        $unit = $this->stocked(10, 3000);

        $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1))->assertCreated();
        $this->actingAs(User::factory()->owner()->create())->postJson('/api/sync/sales', $this->body($unit, 1, [], (string) Str::uuid()))->assertCreated();

        $this->assertSame(2, Device::count());
        $device = Device::findOrFail($this->deviceId);
        $this->assertSame($this->kasir->id, $device->user_id);

        // A second sync from the same device touches it under the session user.
        $owner = User::factory()->owner()->create();
        $this->travelTo(now()->startOfSecond()->addMinutes(5));
        $this->actingAs($owner)->postJson('/api/sync/sales', $this->body($unit, 1))->assertCreated();
        $this->assertSame($owner->id, $device->refresh()->user_id);
        $this->assertTrue($device->last_seen_at->equalTo(now()));
    }

    public function test_the_sold_at_forms_the_device_sends_are_accepted(): void
    {
        $unit = $this->stocked(10, 3000);

        foreach ([now()->subMinute()->utc()->format('Y-m-d\TH:i:s.v\Z'), now()->subMinute()->format('Y-m-d\TH:i:sP')] as $soldAt) {
            $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1, ['sold_at' => $soldAt]))->assertCreated();
        }
    }

    public function test_non_integer_quantities_and_prices_are_invalid_payload_and_nothing_is_stored(): void
    {
        $unit = $this->stocked(10, 3000);
        $line = fn (array $over) => ['lines' => [['product_unit_id' => $unit->id, 'quantity' => 1, 'unit_price' => 3000, ...$over]]];

        foreach ([['quantity' => '2'], ['quantity' => 1.5], ['quantity' => 0], ['unit_price' => '3000'], ['unit_price' => -1], ['promo_id' => '5']] as $over) {
            $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1, $line($over)))
                ->assertStatus(422)->assertJsonPath('reason_code', 'invalid_payload')->assertJsonStructure(['message', 'errors']);
        }
        foreach (['2026-13-45T99:99:99Z', '2026-12-19T03:15:02', 'not a date'] as $soldAt) {
            $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1, ['sold_at' => $soldAt]))
                ->assertStatus(422)->assertJsonPath('reason_code', 'invalid_payload');
        }
        $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1, ['client_total' => '3000']))
            ->assertStatus(422)->assertJsonPath('reason_code', 'invalid_payload');

        $this->assertSame([0, 0], [Sale::count(), RejectedSync::count()]);
    }

    public function test_customer_looking_fields_are_refused_everywhere_and_never_stored(): void
    {
        $unit = $this->stocked(10, 3000);
        $line = ['product_unit_id' => $unit->id, 'quantity' => 1, 'unit_price' => 3000];
        $cases = [
            ['customer_name' => 'Budi'],
            ['phone' => '0812'],
            ['whatsapp' => '0812'],
            ['email' => 'a@b.c'],
            ['lines' => [$line + ['customer_name' => 'Budi']]],
            ['payment' => ['method' => 'tunai', 'paid' => 3000, 'phone' => '0812']],
            ['transaction_discount' => ['type' => 'percent', 'value' => 100, 'email' => 'a@b.c']],
            ['lines' => [$line + ['manual_discount' => ['type' => 'nominal', 'value' => 100, 'note' => 'Budi']]]],
        ];

        foreach ($cases as $extra) {
            $this->actingAs($this->kasir)->postJson('/api/sync/sales', $this->body($unit, 1, $extra))
                ->assertStatus(422)->assertJsonPath('reason_code', 'invalid_payload');
        }

        $this->assertSame([0, 0], [Sale::count(), RejectedSync::count()]);
    }

    /** The body the till sends: $quantity of $unit, paid exactly, from this test's device by the Kasir. */
    private function body(ProductUnit $unit, int $quantity, array $overrides = [], ?string $deviceId = null): array
    {
        $total = $unit->sell_price * $quantity;

        return $overrides + [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => $deviceId ?? $this->deviceId,
            'sold_at' => now()->toIso8601String(),
            'cashier_id' => $this->kasir->id,
            'lines' => [['product_unit_id' => $unit->id, 'quantity' => $quantity, 'unit_price' => $unit->sell_price, 'promo_id' => null, 'manual_discount' => null]],
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => $total],
            'client_total' => $total,
        ];
    }

    private function stocked(int $stock, int $price): ProductUnit
    {
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => $price]);
        PriceChange::where('product_unit_id', $product->baseUnit()->id)->update(['effective_at' => now()->subDays(2)]);
        StockMovement::record($product, $stock, 'adjustment', User::factory()->owner()->create(), 'Stok awal');

        return $product->baseUnit();
    }
}

/** The framework skips the CSRF check while running unit tests; this one does not. */
class EnforcedForgeryCheck extends PreventRequestForgery
{
    protected function runningUnitTests()
    {
        return false;
    }
}

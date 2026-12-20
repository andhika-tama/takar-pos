<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** PAY-1..PAY-3, SELL-9: the payment rules and POST /pos/checkout. */
class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->owner()->create();
        $this->product = Product::factory()->create();
        $this->product->baseUnit()->update(['sell_price' => 12000]);
        StockMovement::record($this->product, 10, 'adjustment', $owner, 'Stok awal');
    }

    private function body(array $override = []): array
    {
        return $override + [
            'checkout_key' => (string) Str::uuid(),
            'lines' => [['product_unit_id' => $this->product->baseUnit()->id, 'quantity' => 2]],
            'payment' => ['method' => 'tunai', 'paid' => 30000],
            'client_total' => 24000,
        ];
    }

    private function checkout(array $body, string $role = 'kasir')
    {
        return $this->actingAs(User::factory()->{$role}()->create())->postJson('/pos/checkout', $body);
    }

    public function test_tunai_pays_and_change_is_stored_for_both_roles(): void
    {
        foreach (['owner', 'kasir'] as $role) {
            $response = $this->checkout($this->body(), $role)->assertCreated();
            $sale = Sale::findOrFail($response->json('sale_id'));
            $response->assertExactJson(['sale_id' => $sale->id, 'number' => $sale->number, 'receipt_url' => route('sales.receipt', $sale)]);
            $this->assertSame([30000, 6000], [$sale->payment->amount_tendered, $sale->payment->change_amount]);
        }
    }

    public function test_a_replayed_key_answers_200_with_the_same_sale(): void
    {
        $body = $this->body();
        $first = $this->checkout($body)->assertCreated();

        $this->checkout($body)->assertOk()->assertJsonPath('sale_id', $first->json('sale_id'));
        $this->assertSame(1, Sale::count());
    }

    public function test_tunai_below_the_total_is_refused_and_nothing_is_written(): void
    {
        $this->checkout($this->body(['payment' => ['method' => 'tunai', 'paid' => 23999]]))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'payment')
            ->assertJsonPath('cart.grand_total', 24000);

        $this->assertSame([0, 0, 10], [Sale::count(), Payment::count(), $this->product->refresh()->stock_on_hand]);
    }

    public function test_exact_cash_gives_zero_change(): void
    {
        $this->checkout($this->body(['payment' => ['method' => 'tunai', 'paid' => 24000]]))->assertCreated();
        $this->assertSame(0, Payment::sole()->change_amount);
    }

    public function test_qris_needs_confirmation(): void
    {
        foreach ([['method' => 'qris'], ['method' => 'qris', 'confirmed' => false]] as $payment) {
            $this->checkout($this->body(['payment' => $payment]))->assertStatus(422)->assertJsonPath('reason', 'payment');
        }
        $this->assertSame(0, Sale::count());

        $this->checkout($this->body(['payment' => ['method' => 'qris', 'confirmed' => true, 'reference' => '1234']]))->assertCreated();
        $this->assertSame([24000, 0, true, '1234'], [Payment::sole()->amount_tendered, Payment::sole()->change_amount, Payment::sole()->qris_confirmed, Payment::sole()->qris_reference]);
    }

    public function test_the_database_also_refuses_an_unconfirmed_qris_payment(): void
    {
        $sale = $this->sellOnce();

        $this->expectException(QueryException::class);
        DB::table('payments')->insert(['sale_id' => $sale->id, 'method' => 'qris', 'amount_tendered' => 1, 'change_amount' => 0, 'qris_confirmed' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function sellOnce(): Sale
    {
        return Sale::findOrFail($this->checkout($this->body())->json('sale_id'));
    }

    public function test_the_reference_is_at_most_32_characters(): void
    {
        $this->checkout($this->body(['payment' => ['method' => 'qris', 'confirmed' => true, 'reference' => str_repeat('a', 33)]]))
            ->assertStatus(422)->assertJsonValidationErrors('payment.reference');

        $this->checkout($this->body(['payment' => ['method' => 'qris', 'confirmed' => true, 'reference' => str_repeat('a', 32)]]))->assertCreated();
    }

    public function test_a_second_payment_row_for_one_sale_is_refused_by_the_database(): void
    {
        $sale = $this->sellOnce();

        $this->expectException(QueryException::class);
        DB::table('payments')->insert(['sale_id' => $sale->id, 'method' => 'tunai', 'amount_tendered' => 1, 'change_amount' => 0]);
    }

    public function test_huge_numbers_get_a_validation_error_not_an_overflow(): void
    {
        $line = ['product_unit_id' => $this->product->baseUnit()->id];
        foreach ([
            ['lines' => [$line + ['quantity' => 9223372036854775807]]],
            ['lines' => [$line + ['quantity' => 100001]]],
            ['payment' => ['method' => 'tunai', 'paid' => 9223372036854775807]],
            ['client_total' => 9223372036854775807],
            ['transaction_discount' => ['type' => 'nominal', 'value' => 9223372036854775807]],
            ['lines' => [$line + ['quantity' => 1, 'manual_discount' => ['type' => 'nominal', 'value' => 9223372036854775807]]]],
        ] as $override) {
            $this->checkout($this->body($override))->assertStatus(422)->assertJsonMissingPath('reason');
        }
    }

    public function test_bad_input_shapes_get_a_validation_error(): void
    {
        foreach ([
            ['checkout_key' => 'nope'],
            ['lines' => []],
            ['payment' => ['method' => 'kartu']],
            ['payment' => ['method' => 'tunai']],
            ['payment' => ['method' => 'tunai', 'paid' => 1.5]],
            ['client_total' => -1],
            ['transaction_discount' => ['type' => 'percent', 'value' => 10001]],
            ['lines' => [['product_unit_id' => 1, 'quantity' => 0]]],
        ] as $override) {
            $this->checkout($this->body($override))->assertStatus(422)->assertJsonMissingPath('reason');
        }
    }

    public function test_a_price_mismatch_answers_422_with_the_server_cart(): void
    {
        $this->checkout($this->body(['client_total' => 1000]))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'price_mismatch')
            ->assertJsonPath('cart.grand_total', 24000)
            ->assertJsonStructure(['message']);
    }

    public function test_a_guest_cannot_check_out(): void
    {
        $this->postJson('/pos/checkout', $this->body())->assertUnauthorized();
    }
}

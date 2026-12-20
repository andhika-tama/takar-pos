<?php

namespace Tests\Feature;

use App\Jobs\RefreshForecasts;
use App\Livewire\Restock;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** RST-6, plan D14: selling and the restock page never call the forecast service; only the queued job does. */
class ForecastIndependenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The forecast host is unreachable: any request would throw.
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
    }

    public function test_checkout_succeeds_with_the_forecast_host_down(): void
    {
        $owner = User::factory()->owner()->create();
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => 5000]);
        StockMovement::record($product, 10, 'adjustment', $owner, 'Stok awal');

        $this->actingAs(User::factory()->kasir()->create())->postJson('/pos/checkout', [
            'checkout_key' => (string) Str::uuid(),
            'lines' => [['product_unit_id' => $product->baseUnit()->id, 'quantity' => 2]],
            'payment' => ['method' => 'tunai', 'paid' => 10000],
            'client_total' => 10000,
        ])->assertCreated();

        $this->assertSame(1, Sale::count());
        $this->assertSame(8, $product->refresh()->stock_on_hand);
        Http::assertNothingSent();
    }

    public function test_the_restock_page_and_its_refresh_action_only_queue_the_job(): void
    {
        Bus::fake();
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)->get('/restock')->assertOk();
        Livewire::actingAs($owner)->test(Restock::class)->call('refreshForecasts')->assertOk();

        Bus::assertDispatched(RefreshForecasts::class);
        Http::assertNothingSent();
    }
}

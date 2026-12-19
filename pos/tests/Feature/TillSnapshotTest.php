<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** OFF-1, OFF-11: the till snapshot and device registration. */
class TillSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_has_units_stock_user_and_no_cost_for_both_roles(): void
    {
        $product = Product::factory()->create(['name' => 'Indomie', 'cost_price' => 2777]);
        $product->baseUnit()->update(['sell_price' => 3500, 'barcode' => '8990001']);
        StockMovement::record($product, 40, 'adjustment', User::factory()->owner()->create(), 'Stok awal');
        ProductUnit::factory()->for($product)->create(['name' => 'pak', 'factor' => 5, 'deactivated_at' => now()]);
        Product::factory()->create(['name' => 'Lama', 'deactivated_at' => now()]);

        foreach ([User::factory()->owner()->create(), User::factory()->kasir()->create()] as $user) {
            $json = $this->actingAs($user)->getJson('/api/till/snapshot')->assertOk()
                ->assertJsonPath('user.id', $user->id)
                ->assertJsonCount(1, 'products')
                ->assertJsonPath('products.0.stock_on_hand', 40)
                ->assertJsonCount(1, 'products.0.units')
                ->assertJsonPath('products.0.units.0.sell_price', 3500)
                ->assertJsonPath('products.0.units.0.barcode', '8990001')
                ->assertJsonStructure(['categories', 'promos', 'tax', 'discount_limit_bp', 'shop', 'generated_at']);
            $this->assertStringNotContainsString('cost', $json->getContent());
        }
    }

    public function test_snapshot_needs_a_session(): void
    {
        $this->getJson('/api/till/snapshot')->assertUnauthorized();
    }

    public function test_device_registers_201_then_200_and_last_seen_updates(): void
    {
        $user = User::factory()->kasir()->create();
        $id = (string) Str::uuid();

        $this->travelTo(now()->subHour());
        $this->actingAs($user)->postJson('/api/devices', ['id' => $id, 'label' => 'HP kasir'])
            ->assertCreated()->assertExactJson(['id' => $id, 'label' => 'HP kasir']);
        $first = Device::find($id)->last_seen_at;

        $this->travelBack();
        $this->actingAs($user)->postJson('/api/devices', ['id' => $id])
            ->assertOk()->assertJsonPath('label', 'HP kasir');
        $this->assertTrue(Device::find($id)->last_seen_at->gt($first));
        $this->assertSame($user->id, Device::find($id)->user_id);
    }

    public function test_device_label_defaults_and_input_is_validated(): void
    {
        $user = User::factory()->owner()->create();
        $id = (string) Str::uuid();

        $this->actingAs($user)->postJson('/api/devices', ['id' => $id])
            ->assertCreated()->assertJsonPath('label', 'Perangkat '.strtoupper(substr($id, 0, 4)));

        $this->actingAs($user)->postJson('/api/devices', ['id' => 'nope'])->assertUnprocessable();
        $this->actingAs($user)->postJson('/api/devices', ['id' => (string) Str::uuid(), 'label' => str_repeat('x', 41)])->assertUnprocessable();
    }
}

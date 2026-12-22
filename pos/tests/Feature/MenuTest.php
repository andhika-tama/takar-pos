<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\RejectedSync;
use App\Models\StockGap;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Support\Menu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** REDESIGN.md section 6: the Owner's destinations, their tabs and their counts. */
class MenuTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_owner_page_has_exactly_one_active_destination(): void
    {
        $destinations = Menu::for(User::factory()->owner()->create());
        // Downloads and the till are not pages.
        $pages = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => in_array('GET', $route->methods()) && (in_array('can:owner', $route->gatherMiddleware()) || in_array($route->getName(), ['home', 'closing'])))
            ->map(fn (RoutingRoute $route) => $route->getName())
            ->reject(fn (string $name) => Str::is(['exports.*', 'data.backup', 'data.csv'], $name));

        $this->assertGreaterThan(15, $pages->count());
        foreach ($pages as $name) {
            $this->assertCount(1, array_filter($destinations, fn (array $d) => Str::is($d['routes'], $name)), $name);
        }
        foreach ($destinations as $destination) {
            foreach ($destination['tabs'] as $tab) {
                $this->assertTrue(Str::is($destination['routes'], $tab['route']), $tab['route']);
            }
        }
    }

    public function test_a_zero_count_does_not_appear(): void
    {
        $menu = Menu::for(User::factory()->owner()->create());

        $this->assertSame([], array_filter([
            ...array_column($menu, 'count'),
            ...array_column(array_merge(...array_column(array_values($menu), 'tabs')), 'count'),
        ], fn ($count) => $count !== null));
    }

    public function test_open_things_are_counted_once_per_request(): void
    {
        $owner = User::factory()->owner()->create();
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create(['stock_on_hand' => 5]); // never sold: a slow mover

        foreach (['succeeded' => 3, 'failed' => 0] as $status => $quantity) {
            $run = ForecastRun::create(['status' => $status, 'started_at' => now(), 'finished_at' => now()]);
            $result = new ForecastResult([
                'status' => 'ok', 'forecast' => [], 'baseline' => [], 'suggested_quantity' => $quantity, 'on_hand_snapshot' => 0,
                'on_order_snapshot' => 0, 'pack_size_snapshot' => 1, 'purchase_unit_name' => 'pcs', 'base_unit_name' => 'pcs',
            ]);
            $result->forecast_run_id = $run->id;
            $result->product_id = $product->id;
            $result->save();
        }
        SupplierOrder::create(['supplier_id' => $supplier->id, 'status' => 'draft', 'created_by' => $owner->id]);
        SupplierOrder::create(['supplier_id' => $supplier->id, 'status' => 'ordered', 'created_by' => $owner->id]);
        RejectedSync::create([
            'checkout_key' => (string) Str::uuid(), 'device_id' => Device::touchFor((string) Str::uuid(), $owner, 'HP')->id,
            'payload' => [], 'reason_code' => RejectedSync::PRICE_MISMATCH, 'received_at' => now(),
        ]);

        DB::enableQueryLog();
        $menu = Menu::for($owner);
        $queries = count(DB::getQueryLog());
        $this->assertSame($menu, Menu::for($owner));
        $this->assertCount($queries, DB::getQueryLog());
        $this->assertSame(5, $queries); // one per count

        $tabs = fn (string $key) => array_column($menu[$key]['tabs'], 'count', 'label');
        $this->assertSame(1, $menu['sales']['count']);
        $this->assertSame(1, $tabs('sales')['Perlu dicek']);
        $this->assertNull($tabs('stock')['Selisih']); // StockGapTest makes real gaps; none here
        $this->assertSame(['Saran belanja' => 1, 'Pesanan' => 1, 'Supplier' => null, 'Jarang laku' => 1], $tabs('restock'));
    }

    public function test_a_kasir_and_a_guest_get_no_menu(): void
    {
        DB::enableQueryLog();
        $this->assertSame([], Menu::for(User::factory()->kasir()->make()));
        $this->assertSame([], Menu::for(null));
        $this->assertSame([], DB::getQueryLog());
    }
}

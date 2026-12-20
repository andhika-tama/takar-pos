<?php

namespace Tests\Feature;

use App\Jobs\RefreshForecasts;
use App\Livewire\Products;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RST-3, RST-6, UNIT-4, PRIV-2, plan D14/D20: the queued job is the only caller of the forecast service. */
class RefreshForecastsTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private const URL = 'http://forecast:8001/restock';

    private User $owner;

    private Product $gula;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-06-10 12:00', 'Asia/Jakarta'));
        $this->owner = User::factory()->owner()->create();
        ShopSetting::current()->update(['service_level' => 95, 'review_period_days' => 14]);

        $supplier = Supplier::factory()->create(['name' => 'CV Maju Jaya', 'lead_time_days' => 5, 'min_order_qty' => 2]);
        $this->gula = Product::factory()->create(['name' => 'Gula Pasir 1 kg', 'supplier_id' => $supplier->id]);
        $dus = ProductUnit::factory()->for($this->gula)->create(['name' => 'dus', 'factor' => 24]);
        $this->gula->update(['purchase_unit_id' => $dus->id]);
        StockMovement::record($this->gula, 100, 'adjustment', $this->owner, 'Stok awal');
        $this->gula->forceFill(['on_order' => 24])->save();

        $this->travelTo(CarbonImmutable::parse('2026-05-27 10:00', 'Asia/Jakarta'));
        $this->sell($this->owner, [[$this->gula->baseUnit(), 12]]);
        $this->travelTo(CarbonImmutable::parse('2026-06-10 12:00', 'Asia/Jakarta'));
    }

    private function serviceResult(int $productId, array $override = []): array
    {
        return $override + [
            'product_id' => $productId,
            'status' => 'ok',
            'demand_class' => 'smooth',
            'method' => 'SBA',
            'forecast' => [12.0, 12.0, 12.0, 12.0],
            'baseline' => [11.25, 11.25, 11.25, 11.25],
            'weekly_rate' => 12.0,
            'demand_deviation' => 3.5,
            'safety_stock' => 4.6,
            'reorder_point' => 13.17,
            'target_level' => 41.2,
            'suggested_quantity' => 48,
        ];
    }

    public function test_payload_sends_purchase_unit_factor_and_moq_in_base_units_and_nothing_about_people(): void
    {
        $loose = Product::factory()->create(); // no supplier, base unit as purchase unit
        Product::factory()->create(['deactivated_at' => now()]); // inactive: not sent
        Http::fake([self::URL => Http::response(['results' => [$this->serviceResult($this->gula->id), $this->serviceResult($loose->id, ['status' => 'missing_lead_time', 'suggested_quantity' => null])]])]);

        RefreshForecasts::dispatchSync();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($loose) {
            $this->assertSame(self::URL, $request->url());
            $this->assertSame(['service_level', 'review_period_days', 'items'], array_keys($request->data()));
            $this->assertSame([95, 14], [$request['service_level'], $request['review_period_days']]);
            $this->assertSame([
                [
                    'product_id' => $this->gula->id,
                    'category_id' => $this->gula->category_id,
                    'weekly_sales' => [12, 0],
                    'on_hand' => 88,
                    'on_order' => 24,
                    'lead_time_days' => 5,
                    'min_order_qty' => 48,
                    'pack_size' => 24,
                ],
                [
                    'product_id' => $loose->id,
                    'category_id' => $loose->category_id,
                    'weekly_sales' => [],
                    'on_hand' => 0,
                    'on_order' => 0,
                    'lead_time_days' => null,
                    'min_order_qty' => 1,
                    'pack_size' => 1,
                ],
            ], $request['items']);

            return true;
        });
    }

    public function test_forecast_input_queries_do_not_grow_per_product_beyond_the_weekly_query(): void
    {
        $selects = function (int $extra): int {
            for ($i = 0; $i < $extra; $i++) {
                $p = Product::factory()->create();
                $dus = ProductUnit::factory()->for($p)->create(['name' => 'dus', 'factor' => 12]);
                $p->update(['purchase_unit_id' => $dus->id]);
            }
            Http::fake([self::URL => Http::response(['results' => []])]);
            $n = 0;
            DB::listen(function ($q) use (&$n) {
                if (str_starts_with(strtolower(ltrim($q->sql)), 'select')) {
                    $n++;
                }
            });
            RefreshForecasts::dispatchSync();

            return $n;
        };

        $small = $selects(2); // gula + 2 = 3 products
        $large = $selects(10); // 13 products

        $this->assertLessThanOrEqual(10, $large - $small);
    }

    public function test_a_successful_run_stores_one_result_per_product_with_snapshots(): void
    {
        Http::fake([self::URL => Http::response(['results' => [$this->serviceResult($this->gula->id)]])]);

        RefreshForecasts::dispatchSync();

        $run = ForecastRun::sole();
        $this->assertSame('succeeded', $run->status);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $this->assertNull($run->error);
        $this->assertTrue($run->is(ForecastRun::latestSucceeded()));

        $result = ForecastResult::sole();
        $this->assertSame([$run->id, $this->gula->id, 'ok', 'smooth', 'SBA'], [$result->forecast_run_id, $result->product_id, $result->status, $result->demand_class, $result->method]);
        $this->assertEquals([12, 12, 12, 12], $result->forecast);
        $this->assertEquals([11.25, 11.25, 11.25, 11.25], $result->baseline);
        $this->assertEquals([12.0, 3.5, 4.6, 13.17, 41.2], [$result->weekly_rate, $result->demand_deviation, $result->safety_stock, $result->reorder_point, $result->target_level]);
        $this->assertSame(48, $result->suggested_quantity);
        $this->assertSame([88, 24, 5, 24, 'dus', 'pcs'], [
            $result->on_hand_snapshot, $result->on_order_snapshot, $result->lead_time_snapshot,
            $result->pack_size_snapshot, $result->purchase_unit_name, $result->base_unit_name,
        ]);
    }

    public function test_the_service_down_marks_the_run_failed_and_the_last_good_run_stays(): void
    {
        Http::fake([self::URL => Http::response(['results' => [$this->serviceResult($this->gula->id)]])]);
        RefreshForecasts::dispatchSync();
        $good = ForecastRun::sole();

        $this->travel(1)->days();
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        RefreshForecasts::dispatchSync();

        $failed = ForecastRun::latest('id')->first();
        $this->assertSame('failed', $failed->status);
        $this->assertNotNull($failed->finished_at);
        $this->assertStringContainsString('Connection refused', $failed->error);
        $this->assertTrue($good->is(ForecastRun::latestSucceeded()));
        $this->assertSame(1, ForecastResult::count());
        $this->assertSame($good->id, ForecastResult::sole()->forecast_run_id);
    }

    public function test_a_server_error_also_fails_the_run_and_stores_nothing(): void
    {
        Http::fake([self::URL => Http::response('boom', 500)]);

        RefreshForecasts::dispatchSync();

        $this->assertSame('failed', ForecastRun::sole()->status);
        $this->assertNull(ForecastRun::latestSucceeded());
        $this->assertSame(0, ForecastResult::count());
    }

    public function test_it_runs_nightly_at_two_in_the_shop_zone(): void
    {
        ShopSetting::current()->update(['time_zone' => 'Asia/Makassar']);
        $this->app->make(Kernel::class)->bootstrap(); // loads routes/console.php
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->description, RefreshForecasts::class));
        $this->assertNotNull($event, 'RefreshForecasts is not scheduled.');

        $this->travelTo(CarbonImmutable::parse('2026-06-10 02:00', 'Asia/Makassar'));
        $this->assertTrue($event->isDue($this->app) && $event->filtersPass($this->app));

        $this->travelTo(CarbonImmutable::parse('2026-06-10 02:00', 'Asia/Jakarta')); // 03:00 WITA
        $this->assertFalse($event->isDue($this->app) && $event->filtersPass($this->app));
    }

    public function test_a_never_sold_product_with_a_result_can_still_be_deleted(): void
    {
        $loose = Product::factory()->create();
        Http::fake([self::URL => Http::response(['results' => [$this->serviceResult($this->gula->id), $this->serviceResult($loose->id, ['status' => 'missing_lead_time', 'suggested_quantity' => null])]])]);
        RefreshForecasts::dispatchSync();

        Livewire::actingAs($this->owner)->test(Products::class)->call('remove', $loose->id)->assertOk();

        $this->assertNull(Product::find($loose->id));
        $this->assertSame([$this->gula->id], ForecastResult::pluck('product_id')->all());
    }

    public function test_a_new_run_marks_a_stale_running_run_failed_but_not_a_fresh_one(): void
    {
        $stale = ForecastRun::create(['status' => 'running', 'started_at' => now()->subSeconds(RefreshForecasts::TIMEOUT + 1)]);
        $fresh = ForecastRun::create(['status' => 'running', 'started_at' => now()->subSeconds(10)]);
        Http::fake([self::URL => Http::response(['results' => [$this->serviceResult($this->gula->id)]])]);

        RefreshForecasts::dispatchSync();

        $stale->refresh();
        $this->assertSame('failed', $stale->status);
        $this->assertNotNull($stale->finished_at);
        $this->assertStringContainsString('stopped before it finished', $stale->error);
        $this->assertSame('running', $fresh->refresh()->status);
    }
}

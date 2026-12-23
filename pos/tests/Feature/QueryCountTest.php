<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\CloseDay;
use App\Actions\CorrectSale;
use App\Actions\CreateSupplierOrders;
use App\Actions\MarkOrderOrdered;
use App\Actions\ReceiveStock;
use App\Actions\RecordCount;
use App\Actions\ResolveRejectedSync;
use App\Livewire\RejectedSales;
use App\Models\Category;
use App\Models\Device;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\RejectedSync;
use App\Models\ShopSetting;
use App\Models\StockCount;
use App\Models\StockGap;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** REDESIGN.md section 11: no Owner page runs a query per row, voids and returns included. */
class QueryCountTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private int $rows = 0;

    private ForecastRun $run;

    private StockCount $count;

    /** The product whose stock history is counted. */
    private ?Product $laku = null;

    public function test_no_owner_page_runs_more_queries_for_more_rows(): void
    {
        $this->owner = User::factory()->owner()->create();
        $zone = ShopSetting::current()->time_zone;
        $this->run = ForecastRun::create(['status' => 'succeeded', 'started_at' => now()->subMinute(), 'finished_at' => now()->subMinute()]);
        $this->count = StockCount::create(['status' => 'open', 'started_by' => $this->owner->id]);

        // Tutup kasir always lists seven days and reads each closed one, so all seven are closed from the start.
        foreach (range(0, 6) as $ago) {
            app(CloseDay::class)->handle(CarbonImmutable::now($zone)->subDays($ago), 0, 0, null, $this->owner);
        }

        $this->grow(2); // few enough that no list fills its first page yet
        $few = $this->queries();
        $this->grow(25);

        $this->assertSame($few, $this->queries());
    }

    /** @return array<string, int> page => queries */
    private function queries(): array
    {
        // One sale and one product history as long as the lists, so the detail pages grow too.
        $units = ProductUnit::where('factor', 1)->whereHas('product', fn ($q) => $q->where('name', 'like', 'Laku %'))->orderBy('id')->get();
        $sale = $this->sell($this->owner, $units->map(fn (ProductUnit $unit) => [$unit, 1])->all());
        app(CorrectSale::class)->return($sale, $sale->items->map(fn ($item) => ['sale_item_id' => $item->id, 'quantity' => 1])->all(), 'Rusak', $this->owner);
        $history = $this->laku->id;

        $pages = [
            '/', '/?grain=month', '/products', '/products?filter=perlu', '/products?filter=margin', '/products?filter=promo', '/products?filter=nonaktif',
            '/reports/omzet', '/reports/omzet?grain=day', '/reports/omzet?tab=produk', '/reports/omzet?tab=jam',
            '/sales', '/sales?method=tunai', "/sales/{$sale->id}", '/sales/rejected', '/closing',
            '/stock/receipts', '/stock/adjustments', '/stock/counts', '/stock/gaps', "/stock/movements?product={$history}",
            '/categories', '/suppliers', '/promos', '/restock', '/restock?tab=jarang-laku', '/restock/orders',
            '/staff', '/settings', '/data', '/pos',
        ];
        $counts = [];
        foreach ($pages as $page) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->owner)->get($page)->assertOk();
            DB::disableQueryLog();
            // Ids are blanked: they differ between the two rounds and between suite runs.
            $counts[preg_replace('#(sales/|product=)\d+#', '$1*', $page)] = count(DB::getQueryLog());
        }

        // The handled tab has no address of its own.
        $rejected = Livewire::actingAs($this->owner)->test(RejectedSales::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rejected->set('resolved', true)->assertOk();
        DB::disableQueryLog();
        $counts['handled rejected sales'] = count(DB::getQueryLog());

        return $counts;
    }

    /** One more of everything a page lists, per row, up to $rows. */
    private function grow(int $rows): void
    {
        while ($this->rows < $rows) {
            $i = ++$this->rows;
            $category = Category::factory()->create();
            $supplier = Supplier::factory()->create();
            $kasir = User::factory()->kasir()->create();
            $attributes = ['category_id' => $category->id, 'supplier_id' => $supplier->id, 'cost_price' => 900, 'low_stock_threshold' => 1000];
            // Sells, runs low and is under the margin; has a second unit, a promo and restock advice.
            $sold = Product::factory()->create($attributes + ['name' => "Laku $i"]);
            $sold->baseUnit()->update(['sell_price' => 950]);
            ProductUnit::factory()->for($sold)->create(['factor' => 10, 'sell_price' => 9500]);
            // Stock and no sale: jarang laku, and advice that stays undrafted.
            $idle = Product::factory()->create($attributes + ['name' => "Diam $i"]);
            foreach ([$sold, $idle] as $product) {
                app(AdjustStock::class)->handle($product, 20, 'Stok awal', $this->owner);
                $this->advise($product);
            }
            app(ReceiveStock::class)->handle($supplier, [['product_unit_id' => $sold->baseUnit()->id, 'quantity' => 5, 'unit_cost' => 900]], $this->owner);
            app(RecordCount::class)->handle($this->count, $sold, 3);
            Promo::factory()->create(['created_by' => $this->owner->id])->products()->attach($sold);

            $returned = $this->sell($kasir, [[$sold->baseUnit()->refresh(), 2]]);
            app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);
            app(CorrectSale::class)->void($this->sell($kasir, [[$sold->baseUnit(), 1]]), 'Salah', $this->owner);

            // The product whose history is counted gets one more of every movement, each from its own source.
            $this->laku ??= $sold;
            app(ReceiveStock::class)->handle($supplier, [['product_unit_id' => $this->laku->baseUnit()->id, 'quantity' => 5, 'unit_cost' => 900]], $this->owner);
            app(AdjustStock::class)->handle($this->laku->refresh(), 1, "Bonus $i", $this->owner);
            app(CorrectSale::class)->void($this->sell($kasir, [[$this->laku->baseUnit(), 1]]), 'Salah', $this->owner);

            // Not sold any more; and advice without a supplier, with a quantity and as the service returns it.
            Product::factory()->create($attributes + ['name' => "Nonaktif $i"])->forceFill(['deactivated_at' => now()])->save();
            foreach ([[], ['status' => 'missing_lead_time', 'suggested_quantity' => null]] as $n => $result) {
                $this->advise(Product::factory()->create(['supplier_id' => null, 'name' => "Tanpa supplier $n $i"] + $attributes), $result);
            }

            // Orders for a second product of the supplier: one draft and one ordered each, so Laku stays on the advice.
            foreach (['ordered', 'draft'] as $status) {
                $drafted = Product::factory()->create($attributes + ['name' => "Pesan $status $i"]);
                $this->advise($drafted);
                $order = app(CreateSupplierOrders::class)->handle([$drafted->id], $this->owner)->sole();
                if ($status === 'ordered') {
                    app(MarkOrderOrdered::class)->handle($order);
                }
            }

            $device = Device::touchFor((string) Str::uuid(), $this->owner, "HP $i");
            foreach (['open', 'handled'] as $status) {
                $rejected = RejectedSync::create([
                    'checkout_key' => (string) Str::uuid(), 'device_id' => $device->id, 'reason_code' => RejectedSync::PRICE_MISMATCH,
                    'payload' => ['lines' => [['product_unit_id' => $sold->baseUnit()->id, 'quantity' => 1]]], 'received_at' => now(),
                ]);
                if ($status === 'handled') {
                    app(ResolveRejectedSync::class)->handle($rejected, 'Sudah dicatat', User::factory()->owner()->create());
                }
            }
            foreach (['open', 'closed'] as $status) {
                StockGap::create([
                    'product_id' => $sold->id, 'sale_id' => $returned->id, 'device_id' => $device->id, 'quantity_short' => 1, 'status' => $status,
                    ...($status === 'closed' ? ['counted_stock' => 0, 'closed_by' => $this->owner->id, 'closed_at' => now()] : []),
                ]);
            }
        }
    }

    private function advise(Product $product, array $override = []): void
    {
        $result = new ForecastResult($override + [
            'status' => 'ok', 'forecast' => [], 'baseline' => [], 'suggested_quantity' => 24, 'on_hand_snapshot' => 0,
            'on_order_snapshot' => 0, 'pack_size_snapshot' => 1, 'purchase_unit_name' => 'pcs', 'base_unit_name' => 'pcs',
        ]);
        $result->forecast_run_id = $this->run->id;
        $result->product_id = $product->id;
        $result->save();
    }
}

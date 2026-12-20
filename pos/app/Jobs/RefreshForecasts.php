<?php

namespace App\Jobs;

use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Support\WeeklySales;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * RST-3, RST-6, plan D14/D20: the only caller of the forecast service. Records a run, sends product and sales data only
 * (PRIV-2), and stores one result per product. When the service fails the run is marked failed and the last good
 * run stays on the restock page.
 */
class RefreshForecasts implements ShouldQueue
{
    use Queueable;

    // A failure is recorded on the run; the next nightly run or "Perbarui" tries again.
    public int $tries = 1;

    /** Seconds. A run still `running` after this was killed (timeout, OOM, restart) and never reached the catch. */
    public const TIMEOUT = 150;

    public int $timeout = self::TIMEOUT;

    public function handle(): void
    {
        ForecastRun::stale()->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'The run stopped before it finished (timeout or restart).']);
        $run = ForecastRun::create(['status' => 'running', 'started_at' => now()]);

        try {
            $settings = ShopSetting::current();
            $asOf = CarbonImmutable::now();
            $products = Product::with(['supplier', 'units'])->whereNull('deactivated_at')->orderBy('id')->get()->keyBy('id');

            $items = [];
            $units = [];
            foreach ($products as $product) {
                // Same as Product::purchaseUnit()/baseUnit(), from the loaded units.
                $base = $product->units->firstWhere('factor', 1);
                $purchase = $product->purchase_unit_id ? $product->units->firstWhere('id', $product->purchase_unit_id) : $base;
                $units[$product->id] = [$purchase, $base];
                $items[] = [
                    'product_id' => $product->id,
                    'category_id' => $product->category_id,
                    'weekly_sales' => WeeklySales::forProduct($product, $asOf, $settings->time_zone),
                    'on_hand' => $product->stock_on_hand,
                    'on_order' => $product->on_order,
                    'lead_time_days' => $product->supplier?->lead_time_days,
                    // D20: the service works in base units, so MOQ and pack size are sent as base-unit counts.
                    'min_order_qty' => ($product->supplier?->min_order_qty ?? 1) * $purchase->factor,
                    'pack_size' => $purchase->factor,
                ];
            }

            $results = Http::connectTimeout(5)->timeout(120)
                ->post(rtrim(config('services.forecast.url'), '/').'/restock', [
                    'service_level' => $settings->service_level,
                    'review_period_days' => $settings->review_period_days,
                    'items' => $items,
                ])
                ->throw()
                ->json('results');

            DB::transaction(function () use ($run, $results, $products, $units) {
                foreach ($results as $result) {
                    $product = $products[$result['product_id']];
                    [$purchase, $base] = $units[$product->id];
                    $run->results()->create([
                        'product_id' => $product->id,
                        ...array_intersect_key($result, array_flip([
                            'status', 'demand_class', 'method', 'forecast', 'baseline', 'weekly_rate', 'demand_deviation',
                            'safety_stock', 'reorder_point', 'target_level', 'suggested_quantity',
                        ])),
                        'on_hand_snapshot' => $product->stock_on_hand,
                        'on_order_snapshot' => $product->on_order,
                        'lead_time_snapshot' => $product->supplier?->lead_time_days,
                        'pack_size_snapshot' => $purchase->factor,
                        'purchase_unit_name' => $purchase->name,
                        'base_unit_name' => $base->name,
                    ]);
                }

                $run->update(['status' => 'succeeded', 'finished_at' => now()]);
            });
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now(), 'error' => Str::limit($e->getMessage(), 500)]);
            report($e);
        }
    }
}

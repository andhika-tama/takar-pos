<?php

namespace App\Actions;

use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ORD-1, UNIT-4: turns the latest restock suggestions into one draft per supplier. A product with no supplier, no
 * suggestion, or already on a draft is left out. Quantity = suggestion in whole purchase units, at least the MOQ.
 */
final class CreateSupplierOrders
{
    /**
     * @param  list<int>  $productIds
     * @return Collection<int, SupplierOrder> the drafts that got new lines
     */
    public function handle(array $productIds, User $owner): Collection
    {
        $run = ForecastRun::latestSucceeded();
        if (! $run) {
            return collect();
        }

        $suggestions = ForecastResult::where('forecast_run_id', $run->id)->whereIn('product_id', $productIds)
            ->where('suggested_quantity', '>', 0)->pluck('suggested_quantity', 'product_id');

        return DB::transaction(function () use ($suggestions, $owner) {
            // Read inside the transaction, so the draft check and the inserts see the same state.
            $onDraft = SupplierOrderItem::whereHas('order', fn ($q) => $q->where('status', 'draft'))->with('productUnit:id,product_id')->get()->pluck('productUnit.product_id');
            $products = Product::with('supplier')->whereNotNull('supplier_id')->whereNull('deactivated_at')
                ->whereIn('id', $suggestions->keys())->whereNotIn('id', $onDraft)->orderBy('id')->get();

            return $products->groupBy('supplier_id')->map(function (Collection $group) use ($suggestions, $owner) {
                $order = SupplierOrder::firstOrCreate(['supplier_id' => $group->first()->supplier_id, 'status' => 'draft'], ['created_by' => $owner->id]);
                foreach ($group as $product) {
                    $unit = $product->purchaseUnit();
                    $order->items()->create([
                        'product_unit_id' => $unit->id,
                        'quantity' => max(intdiv($suggestions[$product->id] + $unit->factor - 1, $unit->factor), $product->supplier->min_order_qty),
                    ]);
                }

                return $order;
            })->values();
        });
    }
}

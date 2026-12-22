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
 * A quantity given in $packs (purchase units) replaces the suggestion: still at least the MOQ. 0, or anything that is
 * not an integer, is not ordered.
 */
final class CreateSupplierOrders
{
    /**
     * @param  list<int>  $productIds
     * @param  array<int, mixed>  $packs  product id => purchase units; ids outside $productIds are ignored
     * @return Collection<int, SupplierOrder> the drafts that got new lines
     */
    public function handle(array $productIds, User $owner, array $packs = []): Collection
    {
        $packs = array_map(fn ($pack) => is_int($pack) ? $pack : 0, $packs);
        $run = ForecastRun::latestSucceeded();
        if (! $run) {
            return collect();
        }

        $suggestions = ForecastResult::where('forecast_run_id', $run->id)->whereIn('product_id', $productIds)
            ->where('suggested_quantity', '>', 0)->pluck('suggested_quantity', 'product_id');

        return DB::transaction(function () use ($suggestions, $owner, $packs) {
            // Read inside the transaction, so the draft check and the inserts see the same state.
            $onDraft = SupplierOrderItem::whereHas('order', fn ($q) => $q->where('status', 'draft'))->with('productUnit:id,product_id')->get()->pluck('productUnit.product_id');
            $products = Product::with('supplier')->whereNotNull('supplier_id')->whereNull('deactivated_at')
                ->whereIn('id', $suggestions->keys())->whereNotIn('id', $onDraft)->orderBy('id')->get()
                ->reject(fn (Product $product) => isset($packs[$product->id]) && $packs[$product->id] <= 0);

            return $products->groupBy('supplier_id')->map(function (Collection $group) use ($suggestions, $owner, $packs) {
                $order = SupplierOrder::firstOrCreate(['supplier_id' => $group->first()->supplier_id, 'status' => 'draft'], ['created_by' => $owner->id]);
                foreach ($group as $product) {
                    $unit = $product->purchaseUnit();
                    $order->items()->create([
                        'product_unit_id' => $unit->id,
                        'quantity' => max(
                            // 100000 is the most setQuantity takes on the order itself.
                            isset($packs[$product->id]) ? min($packs[$product->id], 100000) : intdiv($suggestions[$product->id] + $unit->factor - 1, $unit->factor),
                            $product->supplier->min_order_qty,
                        ),
                    ]);
                }

                return $order;
            })->values();
        });
    }
}

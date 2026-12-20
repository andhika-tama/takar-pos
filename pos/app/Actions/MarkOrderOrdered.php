<?php

namespace App\Actions;

use App\Models\SupplierOrder;
use App\Support\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ORD-3: raises each product's on-order by quantity × factor and makes the order final. Audited. */
final class MarkOrderOrdered
{
    /** @throws ValidationException The order is not a draft (already ordered); nothing changed. */
    public function handle(SupplierOrder $order): void
    {
        DB::transaction(function () use ($order) {
            // Conditional, so a double submit changes one row at most and the second call raises nothing.
            $won = DB::update("UPDATE supplier_orders SET status = 'ordered', ordered_at = now(), updated_at = now() WHERE id = ? AND status = 'draft'", [$order->id]);
            if (! $won) {
                throw ValidationException::withMessages(['order' => __('This order is already marked as ordered.')]);
            }

            $items = $order->items()->with('productUnit')->get()->sortBy('productUnit.product_id');
            foreach ($items as $item) {
                DB::update('UPDATE products SET on_order = on_order + ? WHERE id = ?', [$item->quantity * $item->productUnit->factor, $item->productUnit->product_id]);
            }

            AuditLog::record('supplier_order.ordered', $order, ['status' => 'draft'], [
                'status' => 'ordered',
                'items' => $items->map(fn ($i) => ['product_unit_id' => $i->product_unit_id, 'quantity' => $i->quantity])->values()->all(),
            ]);
        });
    }
}

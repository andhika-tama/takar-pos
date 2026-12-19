<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseReceipt;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** STK-2, UNIT-2, UNIT-5: goods received raise stock, lower on-order (not below 0) and set the cost price. */
final class ReceiveStock
{
    /**
     * @param  list<array{product_unit_id: int, quantity: int, unit_cost: int}>  $lines  quantity in whole units, unit_cost per unit
     *
     * @throws ValidationException A line's product or unit is inactive; nothing changed.
     */
    public function handle(Supplier $supplier, array $lines, User $by): PurchaseReceipt
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => __('Add at least one line.')]);
        }
        foreach ($lines as $i => $line) {
            if ($line['quantity'] < 1) {
                throw ValidationException::withMessages(["lines.$i.quantity" => __('Quantity must be at least 1.')]);
            }
            if ($line['unit_cost'] < 0) {
                throw ValidationException::withMessages(["lines.$i.unit_cost" => __('Cost cannot be negative.')]);
            }
        }

        return DB::transaction(function () use ($supplier, $lines, $by) {
            // Lock products then units (ascending id, NO KEY UPDATE: see StockMovement) before the active check, so a
            // deactivation cannot slip in between.
            $unitIds = array_column($lines, 'product_unit_id');
            $products = Product::whereIn('id', ProductUnit::whereIn('id', $unitIds)->select('product_id'))
                ->orderBy('id')->lock('for no key update')->get()->keyBy('id');
            $units = ProductUnit::whereIn('id', $unitIds)->orderBy('id')->lock('for no key update')->get()->keyBy('id');

            foreach ($lines as $i => $line) {
                $unit = $units->get($line['product_unit_id']);
                $unit?->setRelation('product', $products[$unit->product_id]);
                if (! $unit || $unit->deactivated_at || $unit->product->deactivated_at) {
                    throw ValidationException::withMessages([
                        "lines.$i.product_unit_id" => __('This product or unit is inactive. Activate it in Products or choose another.'),
                    ]);
                }
            }

            $receipt = PurchaseReceipt::create(['supplier_id' => $supplier->id, 'user_id' => $by->id]);

            // Ascending product id, like checkout, so the two never lock rows in opposite orders. The sort is
            // stable: two lines for one product apply in the Owner's order, and the last cost wins.
            foreach (collect($lines)->sortBy(fn (array $line) => $units[$line['product_unit_id']]->product_id) as $line) {
                $unit = $units[$line['product_unit_id']];
                $base = $line['quantity'] * $unit->factor;

                $receipt->items()->create($line + ['unit_factor' => $unit->factor]);
                StockMovement::record($unit->product, $base, 'purchase', $by, source: $receipt);
                DB::update('UPDATE products SET on_order = GREATEST(0, on_order - ?), cost_price = ? WHERE id = ?',
                    [$base, Money::divide($line['unit_cost'], $unit->factor), $unit->product_id]);
            }

            return $receipt;
        });
    }
}

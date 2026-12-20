<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\StockCount;
use App\Models\StockCountLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** OPN-1, OPN-2: sets a product's counted quantity (base units) and keeps the stock seen at that moment. */
final class RecordCount
{
    /** @throws ValidationException The count is not open, the product is inactive or outside its category, or the number is invalid. */
    public function handle(StockCount $count, Product $product, int $countedBase): StockCountLine
    {
        if ($countedBase < 0 || $countedBase > 1000000) {
            throw ValidationException::withMessages(['quantity' => __('Enter a quantity from 0 to :max.', ['max' => '1.000.000'])]);
        }

        return DB::transaction(function () use ($count, $product, $countedBase) {
            if (! StockCount::whereKey($count->id)->where('status', 'open')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['count' => __('This count is closed.')]);
            }
            if ($product->deactivated_at || ($count->category_id && $product->category_id !== $count->category_id)) {
                throw ValidationException::withMessages(['search' => __(':name is not part of this count.', ['name' => $product->name])]);
            }

            // Locked, so a sale cannot slip between reading the stock and keeping it.
            $onHand = Product::whereKey($product->id)->lock('for no key update')->value('stock_on_hand');

            return StockCountLine::updateOrCreate(
                ['stock_count_id' => $count->id, 'product_id' => $product->id],
                ['counted' => $countedBase, 'recorded_on_hand' => $onHand, 'counted_at' => now()],
            );
        });
    }
}

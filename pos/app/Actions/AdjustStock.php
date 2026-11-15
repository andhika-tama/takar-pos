<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** STK-3, ACC-6: an Owner's stock change with a reason, in base units. Stock never goes below zero. */
final class AdjustStock
{
    /** @throws ValidationException No reason, a zero delta, or stock would go below zero; nothing changed. */
    public function handle(Product $product, int $delta, string $reason, User $by): StockMovement
    {
        $reason = trim($reason);
        if ($delta === 0) {
            throw ValidationException::withMessages(['quantity' => __('Enter a quantity above zero.')]);
        }
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Write why the stock changes.')]);
        }

        try {
            return DB::transaction(function () use ($product, $delta, $reason, $by) {
                $movement = StockMovement::record($product, $delta, 'adjustment', $by, $reason);
                AuditLog::record('stock.adjusted', $movement, [], [
                    'product_id' => $product->id, 'delta' => $delta, 'reason' => $reason, 'stock_on_hand' => $product->stock_on_hand,
                ]);

                return $movement;
            });
        } catch (QueryException $e) {
            // The database is the guard (no read-then-write race); its refusal becomes a form message.
            if ($e->getCode() !== '23514' || ! str_contains($e->getMessage(), 'products_stock_on_hand')) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'quantity' => __('Stock cannot go below zero. On hand is :count.', ['count' => $product->refresh()->stock_on_hand]),
            ]);
        }
    }
}

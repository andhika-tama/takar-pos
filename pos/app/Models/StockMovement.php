<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * STK-1: one ledger entry. quantity is signed, in base units. Insert-only (a trigger refuses UPDATE and
 * DELETE), so the only way in is record(), which keeps products.stock_on_hand equal to SUM(quantity).
 */
#[Fillable(['product_id', 'quantity', 'type', 'reason', 'source_type', 'source_id', 'user_id'])]
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    /**
     * Inserts the movement and moves stock_on_hand by the same quantity, in one transaction. The UPDATE locks
     * the product row; stock below zero fails on the products_stock_on_hand CHECK (SQLSTATE 23514).
     */
    public static function record(Product $product, int $quantity, string $type, User $by, ?string $reason = null, ?Model $source = null): self
    {
        return DB::transaction(function () use ($product, $quantity, $type, $by, $reason, $source) {
            $row = DB::selectOne('UPDATE products SET stock_on_hand = stock_on_hand + ? WHERE id = ? RETURNING stock_on_hand', [$quantity, $product->id]);
            $product->forceFill(['stock_on_hand' => $row->stock_on_hand])->syncOriginalAttribute('stock_on_hand');

            return self::create([
                'product_id' => $product->id,
                'quantity' => $quantity,
                'type' => $type,
                'reason' => $reason,
                'source_type' => $source ? $source::class : null,
                'source_id' => $source?->getKey(),
                'user_id' => $by->id,
            ]);
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            'sale' => __('Sale'),
            'purchase' => __('Goods received'),
            'adjustment' => __('Adjustment'),
            'return' => __('Return'),
            'sync_gap' => __('Stock gap'),
        };
    }
}

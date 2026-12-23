<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

/**
 * STK-1: one ledger entry. quantity is signed, in base units. Insert-only (a trigger refuses UPDATE and
 * DELETE), so the only ways in are record() and take(), which keep products.stock_on_hand equal to SUM(quantity).
 *
 * Lock rule: use FOR NO KEY UPDATE on products/product_units in any transaction that can run alongside a sale
 * (FOR UPDATE deadlocks with the KEY SHARE locks sale_items take via their FKs); lock order products then units, ascending id.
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

            return self::entry($product, $quantity, $type, $by, $reason, $source);
        });
    }

    /**
     * Plan D4: takes $quantity base units only if that many are on hand (a conditional UPDATE, so parallel
     * takers never oversell). Returns null, with nothing written, when stock is short.
     */
    public static function take(Product $product, int $quantity, string $type, User $by, Model $source): ?self
    {
        return DB::transaction(function () use ($product, $quantity, $type, $by, $source) {
            $row = DB::selectOne('UPDATE products SET stock_on_hand = stock_on_hand - ? WHERE id = ? AND stock_on_hand >= ? RETURNING stock_on_hand',
                [$quantity, $product->id, $quantity]);
            if (! $row) {
                return null;
            }
            $product->forceFill(['stock_on_hand' => $row->stock_on_hand])->syncOriginalAttribute('stock_on_hand');

            return self::entry($product, -$quantity, $type, $by, null, $source);
        });
    }

    private static function entry(Product $product, int $quantity, string $type, User $by, ?string $reason, ?Model $source): self
    {
        return self::create([
            'product_id' => $product->id,
            'quantity' => $quantity,
            'type' => $type,
            'reason' => $reason,
            'source_type' => $source ? $source::class : null,
            'source_id' => $source?->getKey(),
            'user_id' => $by->id,
        ]);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What made the movement: a Sale, a SaleCorrection or a PurchaseReceipt; null for an adjustment. */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** Where it comes from, in words: the reason, else the sale's number or the supplier. */
    public function origin(): ?string
    {
        return $this->reason ?? match ($this->source_type) {
            Sale::class => $this->source->number,
            SaleCorrection::class => $this->source->sale->number,
            PurchaseReceipt::class => $this->source->supplier->name,
            default => null,
        };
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

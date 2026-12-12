<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cost, stock, on-order and the low-stock threshold are in base units (UNIT-2). stock_on_hand and
 * on_order are never mass assigned: stock moves only through the ledger. Active when deactivated_at is null.
 */
#[Fillable(['name', 'category_id', 'supplier_id', 'cost_price', 'low_stock_threshold', 'purchase_unit_id'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['deactivated_at' => 'datetime'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function baseUnit(): ProductUnit
    {
        return $this->units()->where('factor', 1)->firstOrFail();
    }

    /** UNIT-4: the unit named by purchase_unit_id, or the base unit when none is named. */
    public function purchaseUnit(): ProductUnit
    {
        return $this->purchase_unit_id ? $this->units()->findOrFail($this->purchase_unit_id) : $this->baseUnit();
    }

    /** CAT-4: a product with history is deactivated, never deleted. Lists use the same withExists checks. */
    public function hasHistory(): bool
    {
        return $this->stockMovements()->exists() || $this->saleItems()->exists();
    }
}

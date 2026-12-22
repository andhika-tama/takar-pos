<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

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

    public function supplierOrderItems(): HasManyThrough
    {
        return $this->hasManyThrough(SupplierOrderItem::class, ProductUnit::class);
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function baseUnit(): ProductUnit
    {
        return $this->units()->where('factor', 1)->firstOrFail();
    }

    /** "2 dus + 6 pcs": a base-unit count in the largest of the loaded units, or null when that unit does not fit once. */
    public function inUnits(int $count): ?string
    {
        $units = $this->units->whereNull('deactivated_at')->sortBy('factor');
        $large = $units->last();
        if (! $large || $large->factor <= 1 || $count < $large->factor) {
            return null;
        }
        $rest = $count % $large->factor;

        return angka(intdiv($count, $large->factor)).' '.$large->name.($rest ? ' + '.angka($rest).' '.$units->first()->name : '');
    }

    /** UNIT-4: the unit named by purchase_unit_id, or the base unit when none is named. */
    public function purchaseUnit(): ProductUnit
    {
        return $this->purchase_unit_id ? $this->units()->findOrFail($this->purchase_unit_id) : $this->baseUnit();
    }

    /**
     * CAT-6: the name or the category name contains the term, in any case, or one of its units' barcodes (active or
     * not) starts with it. An empty term matches every product. % and _ are matched as typed.
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        $like = addcslashes($term, '%_\\');
        $query->where(fn (Builder $q) => $q->whereLike('name', "%{$like}%")
            ->orWhereHas('category', fn (Builder $category) => $category->whereLike('name', "%{$like}%"))
            ->orWhereHas('units', fn (Builder $unit) => $unit->whereLike('barcode', "{$like}%", caseSensitive: true)));
    }

    /** CAT-4: a product with history is deactivated, never deleted. Lists use the same withExists checks. */
    public function hasHistory(): bool
    {
        return $this->stockMovements()->exists() || $this->saleItems()->exists() || $this->supplierOrderItems()->exists();
    }
}

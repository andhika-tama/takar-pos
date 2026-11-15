<?php

namespace App\Models;

use App\Observers\AuditObserver;
use Database\Factories\ProductUnitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** UNIT-1, UNIT-3: factor counts base units (the base unit has factor 1). Never deleted while its product exists. */
#[Fillable(['product_id', 'name', 'factor', 'sell_price', 'barcode'])]
#[ObservedBy(AuditObserver::class)]
class ProductUnit extends Model
{
    /** @use HasFactory<ProductUnitFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // CAT-5: every sell price a unit has had, with the time it took effect.
        static::created(fn (self $unit) => $unit->recordPrice());
        static::updated(function (self $unit) {
            if ($unit->wasChanged('sell_price')) {
                $unit->recordPrice();
            }
        });
    }

    protected function casts(): array
    {
        return ['deactivated_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function priceChanges(): HasMany
    {
        return $this->hasMany(PriceChange::class);
    }

    private function recordPrice(): void
    {
        $this->priceChanges()->create(['sell_price' => $this->sell_price, 'tiers' => [], 'effective_at' => now()]);
    }
}

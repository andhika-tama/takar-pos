<?php

namespace App\Models;

use App\Observers\AuditObserver;
use Carbon\CarbonInterface;
use Database\Factories\PromoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** PROMO-1: discount_value is basis points (percent) or rupiah per base unit (nominal). In force while starts_at <= t < ends_at. */
#[Fillable(['name', 'discount_type', 'discount_value', 'starts_at', 'ends_at', 'created_by'])]
#[ObservedBy(AuditObserver::class)]
class Promo extends Model
{
    /** @use HasFactory<PromoFactory> */
    use HasFactory;

    // Keep the offset and microseconds: a time typed in the shop's zone must not shift, and ending now must end now.
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }

    public function scopeInForce(Builder $query, CarbonInterface $at): void
    {
        $query->where('promos.starts_at', '<=', $at->format($this->dateFormat))->where('promos.ends_at', '>', $at->format($this->dateFormat));
    }

    /** Promos in force at any moment in [from, to). */
    public function scopeOverlapping(Builder $query, CarbonInterface $from, CarbonInterface $to): void
    {
        $query->where('promos.starts_at', '<', $to->format($this->dateFormat))->where('promos.ends_at', '>', $from->format($this->dateFormat));
    }

    public function hasStarted(): bool
    {
        return $this->starts_at->lte(now());
    }

    public function hasEnded(): bool
    {
        return $this->ends_at->lte(now());
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'promo_products');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'promo_categories');
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }
}

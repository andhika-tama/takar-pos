<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** SELL-3..SELL-7: a completed sale. Made only by Checkout and SyncOfflineSale; insert-only, never edited or deleted. */
#[Fillable([
    'checkout_key', 'cashier_id', 'device_id', 'sold_at', 'received_at', 'clock_flagged', 'cashier_flagged', 'device_sold_at',
    'gross_total', 'item_discount_total', 'transaction_discount_type', 'transaction_discount_value',
    'transaction_discount_amount', 'net_total', 'tax_rate_bp', 'tax_amount', 'grand_total',
])]
class Sale extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['sold_at' => 'datetime', 'received_at' => 'datetime', 'device_sold_at' => 'datetime', 'clock_flagged' => 'boolean', 'cashier_flagged' => 'boolean'];
    }

    /** The transaction number shown on receipts and reports: TRX-000042. */
    protected function number(): Attribute
    {
        return Attribute::get(fn () => 'TRX-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT));
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(SaleCorrection::class);
    }

    public function isVoided(): bool
    {
        return $this->corrections()->where('type', 'void')->exists();
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** OFF-9: an offline sale the server refused, with the body as sent. Insert-only. */
#[Fillable(['checkout_key', 'device_id', 'payload', 'reason_code', 'received_at'])]
class RejectedSync extends Model
{
    public const PRICE_MISMATCH = 'price_mismatch';

    public const PROMO_MISMATCH = 'promo_mismatch';

    public const DISCOUNT_LIMIT = 'discount_limit';

    public const UNKNOWN_PRODUCT = 'unknown_product';

    public const INVALID_PAYLOAD = 'invalid_payload';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['payload' => 'array', 'received_at' => 'datetime'];
    }

    /** Rejections still standing and not yet handled by the Owner. */
    public static function openCount(): int
    {
        return self::standing()->whereDoesntHave('resolution')->count();
    }

    /** One whose key was then recorded as a sale (a lost race with the online path) is no longer a rejection. */
    public function scopeStanding(Builder $query): void
    {
        $query->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sales')->whereColumn('sales.checkout_key', 'rejected_syncs.checkout_key'));
    }

    public function resolution(): HasOne
    {
        return $this->hasOne(RejectedSyncResolution::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}

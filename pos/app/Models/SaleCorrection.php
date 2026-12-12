<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** COR-1..COR-3: a void or return against a sale. Made only by CorrectSale; insert-only. refund_total is paid in cash. */
#[Fillable(['sale_id', 'type', 'reason', 'owner_id', 'refund_total'])]
class SaleCorrection extends Model
{
    public const UPDATED_AT = null;

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleCorrectionItem::class);
    }
}

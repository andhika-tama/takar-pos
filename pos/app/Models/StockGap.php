<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** OFF-8, REV-2: an offline sale took quantity_short base units more than were on hand. Opened by sync, closed by the Owner. */
#[Fillable(['product_id', 'sale_id', 'device_id', 'quantity_short', 'status', 'counted_stock', 'closed_by', 'closed_at'])]
class StockGap extends Model
{
    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public static function openCount(): int
    {
        return self::where('status', 'open')->count();
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
